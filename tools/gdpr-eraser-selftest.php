<?php
// Path: tools/gdpr-eraser-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Erasure self-test on a real database 🗑️🧪 (#510, #535)
 * -----------------------------------------------------------------------------
 * `tools/gdpr-coverage-selftest.php` proves the erasure INSTRUCTIONS are the
 * right ones. It cannot prove they work. This file runs the REAL
 * `GdprEraser::execute()` against a throwaway database and looks at the rows
 * afterwards.
 *
 * WHY IT EXISTS
 * -------------
 * Until 11 October 2026 nothing ran an erasure before a customer did. The
 * table walk deleted the request it was carrying out, the database deleted the
 * request's audit lines with it, and the run crashed with the person half
 * erased (#510). Eight tables the written list promised to deal with were
 * never touched (#535). Both were found by reading, and both would have been
 * found in seconds by a test like this one.
 *
 * THE MADE-UP WORLD, AND WHY IT IS BUILT BY A LOOP
 * ------------------------------------------------
 * For EVERY instruction `GdprEraser::catalogue()` produces, this file inserts
 * a row that the instruction should find, filling each column by its type from
 * what the database itself says the table looks like. Nothing here lists the
 * tables by hand, so a table added to the catalogue tomorrow is tested
 * tomorrow, without anybody remembering to add it.
 *
 *   P   the person being erased
 *   C   a control: has a row of their own in every table P has one in
 *   D   a second control: named on P's rows wherever a row can name two people
 *       ("created by D, last changed by P")
 *
 * Rows are inserted with foreign-key checks switched off (a generic row cannot
 * have real parents), and the checks are switched back ON before the erasure
 * runs, so a statement the database would refuse is refused here too.
 *
 * WHAT IT PROVES
 * --------------
 *  1. A run ends, the request survives, and it is closed with the person's
 *     details taken off it.
 *  2. Exactly one audit line per instruction, in order, and the chain verifies.
 *  3. Every delete deletes, every unlink empties the person's own number and
 *     nobody else's, and every "keep" keeps.
 *  4. NOTHING ELSE IN THE WHOLE DATABASE CHANGED. Every row of every table is
 *     fingerprinted before and after; only P's own rows may differ.
 *  5. The tables #535 was about, each by name; and the records that must
 *     never be lost, each by name.
 *  6. A step that fails is recorded, the rest still run, the request goes back
 *     to "pending review" untouched, and a second run finishes the job.
 *  7. If the audit trail cannot be written the run stops, nothing is left
 *     half-recorded, and the request can be run again.
 *  7b. A statement file that cannot be deleted, and a send log that cannot be
 *     updated, each count as a failed step and the request is not closed.
 *  7c. A database missing a COLUMN gives a failed step (the request is not
 *     closed); one missing a whole TABLE gives a skip, because nothing can be
 *     held in a table that is not there.
 *
 * ADDED BY ROLL-OUT PACKAGE A2a (11 October 2026)
 * -----------------------------------------------
 *  3b. OTHER PEOPLE'S RECORDS SURVIVE, proven with rows that really are
 *     linked to each other: a visitor, a salvation card, a task and a rota
 *     slot given to the erased person; a swap request aimed at them; a
 *     child's check-in, a pastoral visit, an expense payment and a Zoom
 *     meeting they worked on; another person's gifts, Gift Aid declaration
 *     and pastoral case. And the erased person's OWN visitor record, pledge
 *     and Zoom connection are gone.
 *  4c. Every column in the whole database that can hold an account number
 *     is given the erased person's number, and afterwards the ones that
 *     still hold it are EXACTLY a named list. This is the check that would
 *     have found the fourteen tables nobody had an instruction for.
 *  5c. The send log: only an entry that IS the address is replaced, never a
 *     longer address that contains it.
 *  7d. The person's photo: what is deleted, and the three things that are
 *     refused (a path outside the uploads folder, a file that is not an
 *     image, a file that cannot be deleted).
 *  9.  A request stuck at "processing" can be put back, a live one cannot,
 *     and the test of "live" does not depend on the server's clock or zone.
 *  10. Filing a request: unconfirmed from "Request data erasure", confirmed
 *     from "Delete my account". And an administrator confirming a waiting
 *     request on the person's behalf, with the audit line that says so.
 *
 * ADDED BY ROLL-OUT PACKAGE A2b (12 October 2026)
 * -----------------------------------------------
 *  11. GIVING RECORDS, with rows that really are linked, at two real
 *     organisations with different rules. A donor WITH a tax declaration:
 *     the declaration keeps their address, the kept row holds their real
 *     name, every claimed gift still leads to the declaration, the tax claim
 *     file still names them, and the statement issued to them is still on
 *     disk. A donor WITHOUT one: the gifts keep amount and date and lose the
 *     name at once. A statement file is NOT deleted at erasure when its
 *     gifts are kept. A failed write of the kept name STOPS the run with the
 *     account not emptied. A second run never overwrites the kept name.
 *  12. THE SCHEDULED CLEARING, through the function the job runs. Nothing is
 *     cleared before an administrator has confirmed the years; nothing while
 *     a hold is on; nothing a year early, nor on the keep-until date itself.
 *     The day after, the name, the address, the link and the kept files go
 *     together, with a line on the ORIGINAL request's trail, whose chain
 *     still verifies. Another organisation's records are untouched, no row
 *     is deleted anywhere, and a second run changes nothing.
 *  13. THE SETTINGS, saved through the routine the page uses: a value outside
 *     its list refuses the whole save; ticking "confirmed" fixes the figure;
 *     changing it un-ticks; a change that would clear kept records needs a
 *     second tick; one organisation's save never touches another's. And an
 *     organisation with NO COUNTRY SET gets the flagged placeholder even
 *     though the installation's own address says "GB". Changing the country
 *     un-ticks "confirmed" as changing the figure does.
 *
 * ADDED BY THE FIX ROUND AFTER THE INDEPENDENT CHECK (12 October 2026)
 * -------------------------------------------------------------------
 *  14. A RUN THAT STOPS PART WAY. The kept name is written near the start of
 *     an erasure and the account is emptied at its end. The checker's two
 *     scenarios are here: a run stops, a gift arrives, and the request is run
 *     again (the kept record must count from the new gift, and read the name
 *     again); and a run stops, the request is cancelled, and the person
 *     carries on as a member (nothing of theirs may be cleared, and the
 *     giving code must not treat them as erased). Also: the question the
 *     cancel page asks; a database without the kept-names table, for a
 *     person with no giving records; envelopes in an open count; a record
 *     with no request left to write its line on; the two holds; and the
 *     lock on the general settings editor.
 *     Section 11 also covers a statement the donor made for themselves.
 *
 * ADDED BY THE SECOND FIX ROUND, AFTER THE NARROW CHECK (12 October 2026)
 * ----------------------------------------------------------------------
 *  15. A RUN THAT STOPS AFTER THE ACCOUNT IS EMPTIED. The walk empties the
 *     account about half way through, not last. The checker's scenario E3:
 *     an "every gift" organisation with a hold on, a run that stops just
 *     after the account is emptied, "which gifts" narrowed, and the request
 *     run again: the kept name, the gifts and the rule stored on the record
 *     must all be as the earlier run left them. And the mirror of it (the
 *     checker's c3 attack): "tax gifts only" widened to "every gift" between
 *     the runs, where a gift and an envelope that today's rule keeps must
 *     keep the donor. A later run never moves the
 *     date earlier and never empties a kept name itself. The checker's race:
 *     a second connection holds the kept row while a gift of today is
 *     recorded, and the clearing must decide again under its lock, with the
 *     kept file untouched. And the wider cancel question: a run that held no
 *     giving records but deleted a membership has "changed something".
 *     Section 14 also proves each of the three parts of "an emptied account"
 *     on its own.
 *
 * WHAT IT CANNOT PROVE
 * --------------------
 * - Sections 11 to 16 use today's real date (they have to: the clearing reads
 *   the clock itself). The date it asks for is the one at the LAST place on
 *   Earth to reach a date, twelve hours behind UTC, whatever zone the
 *   organisation is in (#604), and that is the date this test works out for
 *   itself, in ge_now(). (It used to work out London's and New York's own
 *   dates, which is what the clearing asked before #604: from London's
 *   midnight until 12:00 UTC the test then failed on correct code, and at
 *   no hour could it see early clearing come back. Found by the second
 *   check, 13 October 2026.) So ONE run sees one hour of the day. To see
 *   another, the two clock readers (ge_now() here, and the one in
 *   GivingRetention::today()) are moved together in a COPY of the checkout;
 *   that was done at three other hours when this was changed. Section 16
 *   is the part that does not depend on the hour: Kiritimati's own date is
 *   ahead of the last place's at every hour of every day.
 *   The arithmetic on other dates, on the clock-change nights and at a
 *   financial-year boundary is in tools/giving-retention-selftest.php,
 *   which needs no database.
 * - The rows the LOOP makes are not linked to each other the way real data is
 *   (each has its own made-up numbers). Section 3b adds a small hand-built
 *   set that is linked, and section 4b checks the database's own cascade
 *   rules: no "delete" instruction may cascade into a table that is kept,
 *   apart from a short named list.
 * - Section 9 proves the put-back does not depend on the server's time ZONE.
 *   It does not sit through a real clock change.
 * - Section 15's race holds open the wait for the kept row. The instant
 *   AFTER the clearing's second decision is closed by a lock on the donor's
 *   gifts; no test here can hold that instant open, so that lock is checked
 *   only by reading the source (tools/gdpr-coverage-selftest.php). The race
 *   needs `performance_schema` to be readable (it is, for root, on MySQL
 *   8.0 and 8.4), to see that the other connection is waiting.
 * - It runs on whatever server it is pointed at. It has been run on MySQL
 *   8.0.36 and 8.4.11, and never on MariaDB.
 * - It does not drive the administrator's page; it calls the class.
 * - One place still keeps an erased person's number and is pinned by name
 *   (TEXT_THAT_CAN_HOLD_AN_ACCOUNT_NUMBER): a step of an approval route that
 *   is given to one named person. What that step should become is a decision
 *   nobody has taken. Everything else that keeps a number is kept on purpose
 *   and listed in KNOWN_STILL_NAMED.
 * - Section 4c finds a person column three ways: by GdprEraser's list of
 *   names, by the database's own links to the account table, and by the
 *   SHAPE of the column's name. A column that holds an account number under
 *   a name of some other shape, with no link, would still be missed; so
 *   would a TEXT column other than the one pinned.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_x SELFTEST_DB_PORT=<port> SELFTEST_DB_PASS=<pw> \
 *           php tools/gdpr-eraser-selftest.php
 *         The database must be a throwaway one built from web/_sql/full_schema.sql
 *         and its name must start with selftest_. The account needs the right to
 *         create triggers (sections 6 and 7 plant a failure with one).
 *         Run it as an ordinary user, not as root: section 7b makes a folder
 *         read-only to stop a file being deleted, and nothing stops root.
 * Exit:   0 only when every section was reached, exactly EXPECTED_CHECKS
 *         checks ran, and none failed. 1 otherwise.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/510
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/535
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

// 🧯 Anything thrown outside the checks becomes a plain FAIL line and exit 1,
//    not a stack trace that might happen to contain the word PASS.
set_exception_handler(static function (Throwable $e): void {
    echo 'FAIL — the self-test stopped early: ' . get_class($e) . ': ' . $e->getMessage()
        . ' at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    exit(1);
});

// 🛑 Refuse anything but a throwaway database, before anything is loaded.
$dbName = (string) getenv('SELFTEST_DB_NAME');
if (str_starts_with($dbName, 'selftest_') === false) {
    echo "REFUSED — set SELFTEST_DB_NAME to a database whose name starts with selftest_ (got '{$dbName}').\n";
    echo "This test deletes rows, so it only ever runs on a throwaway database. Nothing was checked.\n";
    exit(1);
}

// 🔢 How many checks this file runs — EXACTLY. A check that never ran cannot
//    fail, so the count is part of the result. Change it only with a check.
const EXPECTED_CHECKS = 337; // #591/#1124 added three to section 25: 334 + 3. #1067 added section 25's ten: 318 + 10. Section LA (the last administrator) added six.
                             // #938/#1065 added section 24's five: 313 + 5.
                             // #970 added two to section 23: 311 + 2.
                             // HOW THE ROUNDS ARE NAMED BELOW: "#941 round N" is the commit
                             // that answered "check round N-1" (the independent check of the
                             // round before). Counts, newest first:
                             //   311 since round 5 (answering check round 4), which added one
                             //       check: an erased account switched back ON gives an empty
                             //       name in the claim file. Round 6 (answering check round
                             //       5) REPLACED that single check with one table-driven check
                             //       over every combination of the facts the claim file's
                             //       query reads, so the count stayed 311. Round 7 (answering
                             //       check round 6) widened that table - a cleared kept row
                             //       WITH a name, and the made-up name in other capitals -
                             //       without adding a check, so it is still 311.
                             //   310 after round 4 (answering check round 3) added nine:
                             //       a home address kept from the ACCOUNT; white space stored
                             //       as NULL; a blank declaration postcode stored as NULL; a
                             //       blank, missing or white-space name stored as NULL; the
                             //       claim file never carrying "[Deleted User]", for a
                             //       just-erased donor and for one whose account was already
                             //       emptied; a row an older version wrote with '' read as
                             //       nothing; step 4's line saying what the earlier record
                             //       held; and a declaration address of only a tab (301 -> 310).
                             //   301 after round 3 (answering check round 2) added three: the
                             //       kept-record line, read back from the row, says "no home
                             //       address" for an account address of '', for none at all,
                             //       and for an address held only at another organisation -
                             //       and each row holds NULL (298 -> 301).
                             //   298 after round 2 (answering check round 1) added one: the
                             //       clearing of a row kept again by a SECOND request goes on
                             //       THAT request's trail (297 -> 298).
                             // 290 before #941 and #927 added seven: section 23 (#941)
                             // added six - the cleared row is reached by the real code
                             // beside a live account; what My data said beforehand is
                             // what the run then did; the row is worked out again and
                             // kept; no gift is left naming her with nothing to clear
                             // it; the line says what happened; and beside an emptied
                             // account a gift still carrying the number loses it. And
                             // section 4c gained one (#927): the label inventory()
                             // gives each anonymised kind of record agrees with
                             // whether the real run left the account number on it.
                             // 276 before two packages landed together: #892 added six
                             // (statement periods naming an impossible day, and both ends of
                             // a period tried with a kept and an unkept gift), and section 22
                             // (#809) added eight: two on erasing the leader who only TYPED
                             // places in, and six on erasing ONE host (their usual place,
                             // the group staying, their listed home, the other host's home
                             // untouched, the hall untouched, and the meeting still pointing
                             // at the emptied home).
                             // 235 before section 19 (#709) added nine; the fix round
                             // replaced its single guard check with eight, giving 251.
                             // Section 20 (#707) then added seven: five on which rows the
                             // change-history step reaches, one on the actor link still
                             // being cut by the ordinary instruction, and one on a second
                             // run. 251 + 7 = 258. Section 21 (#710) added four:
                             // a clean run reported as such, a request whose every
                             // failure is permanent being closed, one that also failed
                             // recoverably NOT being closed, and a guard that the
                             // permanent refusal really was among its failures.
                             // 258 + 4 = 262. The fix round added one more — the
                             // `completed` line must not claim none failed — giving 263.
                             // The #715 check round added case D, where the administrator
                             // IS the person being erased: 264. #723 added one
                             // more — the third-party booking control, which is
                             // what stops the reclassification being widened to
                             // `approvedByID` unnoticed: 265. #721 added one for
                             // the part-written statement file: 266. Its check
                             // round added one more, in the world where the
                             // donor's records are KEPT — the branch the first
                             // version could not reach: 267. #492 part 2 then added
                             // THREE, once the owner had taken the decision the
                             // previous builder correctly refused to take for him
                             // (it had added two and taken them out again, because
                             // a test asserting today's behaviour as correct would
                             // be #709's worst shape): a loan the person
                             // BORROWED loses the telephone number typed about
                             // them; a loan they only APPROVED keeps the real
                             // borrower's number and details; and a loan to
                             // somebody with no account keeps that outsider's
                             // typed name and details. 267 + 3 = 270. #492 part 3
                             // added TWO, one per ground, because one account
                             // holding both cannot tell them apart (#616): a
                             // registration the person only TYPED IN for
                             // somebody else's child is KEPT, and one that is
                             // their own but somebody else typed in is DELETED.
                             // 270 + 2 = 272. #703 (D-016) added one: a DBS
                             // check the person RECORDED keeps their number
                             // and name. 272 + 1 = 273. #703 round 2 (D-110)
                             // added one: a care case the person OPENED keeps
                             // their number and name. 273 + 1 = 274. Round 3
                             // (D-113) added one: what the erasure REPORT says
                             // about kept workers and expense claims. 275.
                             // (The constant read 276 when #891/#892 arrived; the
                             // step to 276 is not recorded here.) #891/#892 added
                             // two: a statement file whose period names a day that
                             // does not exist is DELETED when an unkept gift is on
                             // it and KEPT when only kept gifts are, on every
                             // engine. 278. Its round 4 added three, on the two ENDS
                             // of a period (a kept gift on the first day, on the
                             // last day, and an unkept gift on the first day). 281.
                             // Then one more: an unkept gift on a period's LAST day,
                             // with a kept gift inside, is DELETED. 282.

// The headings that must all be reached for a pass.
const REQUIRED_SECTIONS = ['0', '1', '2', '3', '3b', '4', '4b', '4c', '5', '5b', '5c', '6', '7', '7b', '7c', '7d', '8', '9', '10', '11', '12', '13', '14', '15', '16', '17', '18', '19', '20', '21', '22', '23', '24', '25', 'LA'];

// 🗺️ The made-up people and requests. Every number is 920000 or higher, far
//    above anything the fresh-install script seeds.
const P_A   = 920001; // erased in sections 1-5
const C     = 920002; // control: their own rows
const D     = 920003; // control: named on P's rows
const ADMIN = 920004; // the administrator who presses the button
const P_B   = 920011; // erased in section 6 (a step fails, then a second run)
const P_C   = 920021; // erased in section 7 (the audit trail fails)
const P_E   = 920031; // erased in section 7b (a file, then the send log, cannot be dealt with)
const P_F   = 920041; // erased in section 7c (the database is missing a column and a table)
const P_G   = 920051; // erased in section 7d (a photo that must not, or cannot, be deleted)
const P_S   = 920061; // section 9 (a request stuck at "processing")
const P_T   = 920071; // section 10 (filing a request, and confirming one on the person's behalf)
// Roll-out package A2b: the giving-records people of sections 11 to 13.
const P_H   = 920081; // a donor WITH a tax declaration, at two organisations
const P_I   = 920082; // a donor WITHOUT one
const P_K   = 920083; // a control donor who is never erased
const P_L   = 920084; // a donor whose kept name cannot be written (the run must stop)
const P_M   = 920085; // a second erased donor, whose keep-until date is TODAY
const P_N   = 920086; // an erased donor whose kept statement file cannot be deleted
const P_O   = 920087; // a donor erased when their records are ALREADY past the keep-until date

const REQ_A     = 940001; // P_A's request, the one that is run
const REQ_A_DUP = 940002; // P_A pressed the button twice: still waiting
const REQ_A_OLD = 940003; // an older request of P_A's, cancelled
const REQ_C     = 940004; // C's own waiting request: must not be touched
const REQ_B     = 940011;
const REQ_PC    = 940021;
const REQ_E     = 940031;
const REQ_F     = 940041;
const REQ_A_STUCK = 940005; // another request of P_A's, left at "processing" by a run that died
const REQ_A_SITE2 = 940006; // P_A also asked at a SECOND organisation: still waiting there
const REQ_D_DONE  = 940007; // D's request, completed long ago; P_A was the administrator who ran it
const REQ_G       = 940051;
const REQ_S_OLD   = 940061; // "processing", last sign of a run 20 minutes ago
const REQ_S_LIVE  = 940062; // "processing", last sign of a run 1 minute ago
const REQ_S_NULL  = 940063; // "processing", with no moment recorded (stuck before migration 208)
const REQ_S_DONE  = 940064; // completed
const SITE_2      = 2;      // a second organisation on the same installation
const REQ_H       = 940081;
const REQ_I       = 940082;
const REQ_L       = 940084;
const REQ_M       = 940085;
const REQ_N       = 940086;
const REQ_O       = 940087;
// #626 (27 October 2026), section 17: the activity log's details. The numbers
// are well clear of every other person's: the first draft reused 920091, which
// section 14 already had, and the run stopped on a duplicate account.
const P_LOG   = 920201; // erased in section 17
const REQ_LOG = 940201;

const P_HELD   = 920202; // erased in section 18: his kept rows must go from the holding table too (#694)
const REQ_HELD = 940202;
const P_CARE   = 920301; // erased in section 19: a pastoral visit's notes are reached through the case (#709)
const REQ_CARE = 940301;
const P_HAND_A = 920501; // section 21: a request that simply finishes on a "dealt with by hand" press
const P_HAND_B = 920502; // section 21: a request whose ONLY failure is permanent, so it may be closed
const P_HAND_C = 920503; // section 21: one permanent failure AND one recoverable, so it may NOT be
const P_HAND_D = 920504; // section 21: the administrator IS the person being erased (#715 check round)
const REQ_HAND_A = 940501;
const REQ_HAND_B = 940502;
const REQ_HAND_C = 940503;
const REQ_HAND_D = 940504;
const P_HOST_A    = 920601; // section 22 (#809): the host of a group's usual place AND of a listed home
const P_HOST_B    = 920602; // section 22: the host of another listed home, which must survive
const P_LEADER_SG = 920603; // section 22: the leader who TYPED every place in, and hosts none
const REQ_HOST_A    = 940601;
const REQ_LEADER_SG = 940602;
const SG_HOSTS = 960601;    // section 22: the group whose places those are
const SG_HALL  = 960602;    // section 22: a group whose usual place is marked "not anybody's home"
// #941 (section 23): a kept row an earlier run CLEARED, beside a live account
// and beside an emptied one. Two organisations of their own, so nothing any
// earlier section left at another organisation can answer for these.
const P_CL     = 920701; // section 23: her runs stop twice, the second clears her kept row, she gives again
const P_CE     = 920702; // section 23: an emptied account beside a cleared row, with a gift still carrying the number
const P_SELF   = 920705; // section 23: records a gift for herself and one for somebody else (#970 item 1)
const REQ_SELF = 940705; // section 23: P_SELF's request, carried out to prove her own gift still loses recordedByID (#970)
const REQ_CL   = 940701;
const REQ_CE   = 940702;
const REQ_CL2  = 940703; // section 23: her SECOND request, filed after the first was cancelled
// #941 check round 2: what the kept-record line says when NO home address is kept.
const P_NA_EMPTY = 920711; // section 23: her account's address is '' (a directory saved with the box blank)
const P_NA_NULL  = 920712; // section 23: her account has no address at all
const P_NA_OTHER = 920713; // section 23: no address on the account; a declaration address only at ANOTHER organisation
const REQ_NA_EMPTY = 940711;
const REQ_NA_NULL  = 940712;
const REQ_NA_OTHER = 940713;
// #941 check round 3: section 23's fixtures for what is stored, what the line
// says, and the tax claim file (one donor per branch; see the section).
const SITE_C3 = 15;     // section 23: "every gift", Europe/London, no confirmed figure
const P_K_A = 920721; const REQ_K_A = 940721; // a home address from the ACCOUNT, no declaration
const P_K_B = 920722; const REQ_K_B = 940722; // an account address of white space only
const P_K_C = 920723; const REQ_K_C = 940723; // a declaration whose postcode is ''
const P_K_D = 920724; const REQ_K_D = 940724; // an account name of ''
const P_K_E = 920725; const REQ_K_E = 940725; // no account name at all
const P_K_F = 920726; const REQ_K_F = 940726; // an account name of white space only
const P_K_G = 920727; const REQ_K_G = 940727; // an account already emptied before the run
const P_K_H = 920728; const REQ_K_H = 940728; // a kept row an older version wrote with ''
const P_K_I = 920729; const REQ_K_I = 940729; // an earlier run's row, emptied by step 4
const P_K_J = 920730; const REQ_K_J = 940730; // a declaration whose address is only a tab
const SITE_C4       = 16;     // section 23: the claim file's name rule over every combination (#941 rounds 6 and 7)
const P_TABLE_FIRST = 920800; // section 23: the first of that table's 144 donors (920800-920943)
const SITE_C1  = 13;     // section 23: "every gift" at first, then "tax gifts only"; Europe/London
const SITE_C2  = 14;     // section 23: "every gift", where a planted fault stops the giving step
const P_ASSET   = 921001; // erased in section 24: the scrambled address on their own asset changes and scans goes (#938, #1065)
const P_ASSET_2 = 921002; // section 24: somebody else, whose asset changes and scans must survive whole
const REQ_ASSET = 941001;
const P_GEO     = 921101; // erased in section 25: the remembered map positions of her addresses go (#1067, D-209)
const P_GEO_Q   = 921102; // section 25: somebody else, whose home and group must survive
const P_GEO_S   = 921103; // section 25: shares her directory address; their own record must not change
const P_GEO_M   = 921104; // section 25: an account merged into hers
const P_GEO_K   = 921105; // section 25: erased while the installation's key cannot be read
const REQ_GEO   = 941101;
const REQ_GEO_K = 941102;
const AMR_GEO   = 951101; // section 25: the completed merge of P_GEO_M into P_GEO
const SG_GEO_P  = 960701; // section 25: a group she hosts
const SG_GEO_Q  = 960702; // section 25: a group Quinn hosts, whose place she only typed in
const P_AUDIT   = 920401; // erased in section 20: the change history ABOUT them is emptied (#707)
const P_AUDIT_2 = 920402; // section 20: somebody else, whose history must survive untouched
const REQ_AUDIT = 940401;
const SITE_G1     = 3;      // "tax gifts only" (the default rule), in Europe/London
const SITE_G2     = 4;      // "every gift", in Pacific/Auckland
const SITE_K      = 12;     // section 16: "tax gifts only", in Pacific/Kiritimati, fourteen hours AHEAD of UTC
const P_Q         = 920088; // section 16: an erased donor there, kept until today at the last place on Earth
const REQ_Q       = 940088;
// Section 14 (the fix round after the independent check of 12 October 2026).
const P_R     = 920091; // a run stops, she gives again, and the request is run again
const P_ST    = 920092; // a run stops, the request is cancelled, and he stays a member
const P_U     = 920093; // a run that stops at its FIRST organisation, with nothing done
const P_V     = 920094; // somebody with no giving records, on a database with no kept-names table
const P_W     = 920095; // a donor named on envelopes in counts, open and closed
const REQ_R   = 940091;
const REQ_ST  = 940092; // the request that stops and is cancelled
const REQ_ST2 = 940093; // his later request, which is run to its end
const REQ_U   = 940094;
const REQ_V   = 940095;
const REQ_W   = 940096;
const SITE_F1 = 6;      // these four are all in Europe/London
const SITE_F2 = 7;
const SITE_F3 = 8;
const SITE_F4 = 9;
// Section 15 (the second fix round, after the narrow check of 12 October 2026).
const P_WW    = 920101; // his run stops just AFTER his account is emptied; the rule is then narrowed
const P_WD    = 920102; // the control: her erasure finished under the old rule
const P_NN    = 920103; // her run stops after her account is emptied; her tax declaration is then deleted
const P_XN    = 920104; // no giving records; her run stops after deleting her membership
const REQ_WW  = 940101;
const REQ_WD  = 940102;
const REQ_NN  = 940103;
const REQ_XN  = 940104;
const SITE_F5 = 10;     // "every gift", in Europe/London, with a hold on
const P_PS    = 920105; // his run stops after his account is emptied; the rule is then WIDENED (the checker's c3 attack)
const P_QC    = 920106; // the control for that: her erasure finished under the narrower rule
const REQ_PS  = 940105;
const REQ_QC  = 940106;
const SITE_F6 = 11;     // "tax gifts only" at first, in Europe/London, with a hold on

// Details typed about the person that an instruction must EMPTY, by name.
// Listed here, and not read from the instructions, on purpose: the rest of
// this file works out what to expect from each instruction, so an instruction
// that quietly promised LESS (a column dropped from its list) changed the
// expectation with it and nothing failed. The independent check of
// 11 October 2026 planted exactly that and this test passed.
// "table.matched column" => the columns that must be empty afterwards.
// ADDED 3 November 2026 (#715): the four free-text columns. The independent
// check found that #715's whole behaviour was pinned by NOTHING -- it stopped
// the portal emptying a prayer request's `body` and a pastoral case's
// `summary`, gave each a plausible catalogue excuse, and every gate stayed
// green (eraser 263/263, coverage "All good.", both hard gates OK). The one
// check that did catch a partial revert was static; nothing read the columns
// back out of a database. This list is exactly the remedy its own comment
// above describes, and it had not been updated with the instructions it
// covers -- the "corrected in one place" shape, in the test written to stop it.
const MUST_BE_EMPTIED = [
    'tblPrayerRequests.submitterID' => ['submitterName', 'submitterEmail', 'submitterIP',
                                        'subject', 'body', 'partnerNote'],
    'tblCareCase.personUserID'      => ['personName', 'summary'],
    // #723, 3 November 2026: the booker's own stated reason for wanting the
    // room, and the note refusing them. Added here IN THE SAME CHANGE as the
    // instruction, which is the whole lesson of #715's check round — those
    // four columns went into the instructions and not into this list, and
    // dropping two of them again, each with a plausible catalogue excuse, left
    // every gate green.
    'tblResourceBooking.bookedByID' => ['purpose', 'declineReason'],
    // #492 part 2, 3 November 2026: the telephone number or e-mail address
    // typed into a loan's "Contact details" box, on a loan the erased person
    // BORROWED. Added here IN THE SAME CHANGE as the instruction, for the
    // reason the comment above gives.
    //
    // `counterpartyName` is deliberately NOT listed, although the instruction
    // names it, and the reason is worth being exact about. A loan records its
    // counterparty as EITHER an account OR that typed name and never both
    // (`createLoanRequest()`'s switch), so no row a real erasure finds through
    // the account has a name to empty. Listing it here WOULD pass — the loop
    // below reads the generic world row, which `ge_insert()` fills column by
    // column and so holds both at once — and that pass would be a pass on a
    // state production cannot reach, which proves nothing (#694's lesson). The
    // limit is written down in the instruction's own reason instead (#708's
    // precedent), and section 3b's loan rows are shaped the way real ones are.
    'tblAssetLoans.counterpartyUserID' => ['counterpartyContact'],
    // #938 and #1065 (D-164, D-178): the scrambled network address of the
    // person's own asset changes, and of their own label scans with the
    // browser beside it. Added here IN THE SAME CHANGE as the instructions,
    // for the reason the comment above gives. Section 24 checks the same on
    // real-shaped rows at two organisations, beside somebody else's rows and a
    // scan made without signing in.
    'tblAssetAudit.actorUserID'   => ['ipHash'],
    'tblAssetScanLog.actorUserID' => ['ipHash', 'userAgentHash'],
    // #809 (D-122, D-124): a small group's meeting place, on its HOST. Added
    // in the same change as the instructions, for the reason above. Section 22
    // checks the same thing on real-shaped rows, with two hosts and a leader.
    'tblSmallGroups.hostUserID'      => ['addressLine1', 'addressLine2', 'city', 'region', 'postcode', 'latitude', 'longitude', 'what3words'],
    'tblSmallGroupPlaces.hostUserID' => ['placeLabel', 'addressLine1', 'addressLine2', 'city', 'region', 'postcode', 'countryCode',
                                         'latitude', 'longitude', 'what3words'],
];

// Columns the database will not allow to be emptied, so the person's number
// stays on the row and the audit line says so. This list is EXACT: a new one
// appearing is a decision somebody has to take (migration 192 is where the
// others were made emptiable), not something to wave through.
const KNOWN_LEFT_IN_PLACE = ['tblExpenseClaims.userID'];

// 🧾 EVERY column in the database that still holds the erased person's account
//    number after a complete, successful erasure, with the reason. Section 4c
//    gives every person column in every table the person's number and then
//    compares what is left with this list. IT IS EXACT, BOTH WAYS: a column
//    that still names them and is not here fails, and so does a column listed
//    here that no longer does (the list would then be out of date).
//
//    Adding to this list is a decision, not a tidy-up.
const KNOWN_STILL_NAMED = [
    'kept on purpose, with the number, by an instruction that says so' => [
        'tblGiftAidDeclaration.donorID', 'tblGivingStatementLog.donorID', 'tblDbsChecks.userID',
        // Roll-out package A2b: the row that holds an erased donor's name
        // and address for tax reasons. (`tblGivingEntry.donorID` is NOT on
        // this list only because the made-up gift of sections 1 to 5 is not
        // a kept gift, so it loses its donor. A KEPT gift keeps the number
        // until the keep-until date: section 11 proves that by name.)
        'tblGivingKeptDonors.donorID',
    ],
    'the database does not allow the column to be empty' => [
        'tblExpenseClaims.userID',
    ],
    // 🧾 #703, the owner's decision D-016 (3 November 2026): who made a
    //    pastoral visit, and who recorded a safeguarding check, are KEPT when
    //    that person is erased. D-016 "rules out unlinking the worker". These
    //    two were emptied from 11 October 2026 until #703; if either is
    //    emptied again, this exact list fails in the other direction.
    'kept by the owner\'s decision D-016: who made a pastoral visit or recorded a safeguarding check' => [
        'tblCareVisit.visitedByID', 'tblDbsChecks.recordedByID',
    ],
    // 🧾 #703 round 2: D-110 (who opened a care case) and D-111 (who checked a
    //    child in or out), both 10 November 2026. Emptied until #703.
    'kept by the owner\'s decisions D-110 and D-111: who opened a care case, and who checked a child in or out' => [
        'tblCareCase.openedByID', 'tblKidCheckins.checkedInByID', 'tblKidCheckins.checkedOutByID',
    ],
    // 🔀 #1064 (D-199): a merge record keeps both account NUMBERS, because it is
    //    the only thing that says the two numbers were one person — what an
    //    erasure, "what we hold about you" and the data copy follow. Its
    //    address column (`formerEmail`) IS emptied; the number links only to the
    //    emptied account. The catalogue's reason for `tblAccountMergeSide` says so.
    'kept by D-199: which accounts a merge joined (numbers only; the address on the record is emptied)' => [
        'tblAccountMergeSide.userID',
    ],
    // (A group of 37 columns stood here on 11 October 2026: every table's
    // SECOND "who did it" column, #492. 31 were built that day. The last six
    // were built on 12 October, on Salem874's decisions: five once the
    // database allowed them to be empty, and an accepted invitation, which
    // is now deleted with its person.)
    // (The giver on a counted envelope, `tblCountEnvelopes.giverID`, stood
    // here until roll-out package A2b built it. It is cleared now.)
];

// 🔤 What a person column's NAME looks like. Section 4c treats an integer
//    column as a person column if its name is on GdprEraser's list, OR the
//    database links it to the account table, OR its name has this shape.
//
//    The third way was added on 12 October 2026. Until then a column that
//    was on no list and had no link was invisible here, and the independent
//    check found three that an erasure never reached: who sent an event in,
//    who marked an error as dealt with, and who ran a database upgrade.
const PERSON_COLUMN_SHAPE = '/(?:By|To)(?:User)?ID$|[Uu]serID$|^(?:giver|donor|member|owner|approver|moderator|presenter|viewer|leader|operator|submitter|assignee|reviewer|author|creator)ID$/';

// Columns whose name has that shape and which do NOT hold an account number.
// Exact, both ways: a new look-alike has to be looked at and added here with
// its reason, and an entry that stops being true has to come out.
const LOOKS_LIKE_A_PERSON_COLUMN_AND_IS_NOT = [
    'tblApiKeys.rotatedToID'             => 'the number of the KEY that replaced this one',
    'tblAssetOwners.ownerID'             => 'this table\'s own row number',
    'tblExternalAudienceMembers.ownerID' => 'the number of the calendar, choice or rule the list belongs to',
    'tblVenueAgreements.supersededByID'  => 'the number of the AGREEMENT that replaced this one',
];

// 📝 TEXT that can hold an account number, which an erasure does NOT clear.
//    Pinned here so that it is known, and so that building it changes this
//    list. A step of an approval route can be given to a role, a group, or
//    ONE NAMED PERSON, and then `assigneeValue` holds that person's account
//    number as text. It does not say who did something; it says who MUST.
//    Emptying it would leave a step that nobody can approve, so what the
//    step should become is a decision, and none has been taken.
const TEXT_THAT_CAN_HOLD_AN_ACCOUNT_NUMBER = [
    'tblWorkflowSteps.assigneeValue' => 'who an approval step is given to, when it is one named person',
];

// 🧍 The account row after an erasure, column by column. EXACT, both ways:
//    every column of tblUsers must be in one of these two lists, a column in
//    the first must hold exactly the value given, and a column in the second
//    must be as it was.
//
//    Added on 12 October 2026. The checks on the emptied account used to
//    name fifteen columns, and the independent check took `displayPhone` out
//    of the eraser's list and every test still passed: the person's second
//    telephone number stayed on an "emptied" account and nothing said so.
//    '@request' stands for that request's own made-up address.
const ACCOUNT_AFTER_ERASURE = [
    'fullName' => '[Deleted User]', 'emailAddress' => '@request',
    'isActive' => 0, 'isAdmin' => 0, 'isRootAdmin' => 0, 'totpEnabled' => 0,
    'phoneNumber' => null, 'avatarPath' => null, 'locale' => null, 'notifyPrefs' => null, 'totpSecret' => null,
    'totpLastStep' => null,
    'calendarToken' => null, 'displayBio' => null, 'displayPhoto' => null, 'displayPhone' => null,
    'displayAddress' => null, 'latitude' => null, 'longitude' => null, 'what3words' => null,
    // #1064 (D-200): the address the account held before somebody else changed it.
    'earlierEmails' => null,
];
// Not about the person: the row's own number and date, and switches that
// have nothing left to show once the columns above are empty.
//
// `signInVersion` (#598, migration 270) joined on 10 November 2026, found by
// the whole-suite run rather than by #598's own checks. It is a counter raised
// by a random step whenever a password is reset or changed, so it says nothing
// about the person. Leaving it is safe because an erasure already switches the
// account off (`isActive` above), and `Auth::endSessionOfInactiveAccount()`
// ends any session of an inactive account on its next request, whatever
// number the session carries.
//
// `signInChangedByOtherAtUtc` (#1064, migration 299) joined on 16 November
// 2026, found by the whole-suite run. It is only the MOMENT somebody other than
// the account last chose its way in, which the account merge reads; it holds no
// name, address or number of anybody, and an erased account can never agree to
// a merge anyway (it is switched off and refused as erased).
const ACCOUNT_COLUMNS_LEFT_AS_THEY_WERE = [
    'userID', 'createdAt', 'sabbathHonour', 'visibilityName', 'visibilityRoles', 'visibilityEmail', 'visibilityPhone',
    'visibilityAddress', 'visibilityCoords', 'visibilityBio', 'visibilityPhoto', 'signInVersion',
    'signInChangedByOtherAtUtc',
];

// Person columns section 4c could not put a made-up row in, so it says nothing
// about them. Exact, for the same reason.
const COULD_NOT_BE_TRIED = [];

// A delete that the database carries on into a table whose records are KEPT.
// Each is here on purpose, with its reason; section 4b fails on any other.
// "parent -> child" => why it is right.
const CASCADES_INTO_KEPT_TABLES = [
    'tblVisitor -> tblVisitorContact' => 'The only visitor record an erasure deletes is the erased person\'s OWN (matched on '
        . '`convertedUserID`). The follow-up notes under it are about them, so they go with it. A note the person WROTE '
        . 'about somebody else\'s visitor record is kept (section 3b proves both).',
    'tblZoomAccount -> tblZoomMeeting' => 'A meeting made through the erased person\'s own Zoom connection is a room in '
        . 'THEIR Zoom account, which the portal cannot open once the connection is gone. Salem874 decided on 11 October '
        . '2026 that it goes with the connection. A meeting they made through somebody else\'s connection is kept.',
    'tblTeamsAccount -> tblTeamsMeeting' => 'The same shape as Zoom\'s: a Teams meeting made through the erased person\'s '
        . 'own Microsoft connection is in THEIR Microsoft account, which the portal cannot reach once the keys are gone, '
        . 'so its link goes with the connection. Every Teams connection is one person\'s own.',
    // 🧾 Added by #706 (2 November 2026), and the reason it reads oddly is worth
    //    knowing. Which day of a reading plan somebody finished is a record of
    //    what a NAMED PERSON did, so it should go — and it does. But the row
    //    carries no account number of its own, so no instruction can find the
    //    person in it, and the coverage test refuses an entry that claims an
    //    action with no column to act on (#535). So the catalogue records it as
    //    kept, and the database is what removes it: the enrolment above it does
    //    carry the account number, is erased outright, and these rows go with
    //    it. The entry's reason says exactly that.
    //
    //    IT DIFFERS FROM THE TWO ABOVE IN ONE WAY. They are `unlink`, because
    //    each has an actor column to detach (`contactedByID`, `createdByID`).
    //    This one has NO column at all, which is why it could not be `unlink`
    //    and had to be recorded as kept instead. The outcome is the same: the
    //    rows are gone.
    'tblReadingPlanEnrollment -> tblReadingPlanProgress' => 'Which days of a reading plan the erased person '
        . 'finished. The enrolment is theirs and is deleted outright, and the progress rows under it are about '
        . 'nobody else, so they go with it. The row itself is two numbers and a date - no name, no free text - '
        . 'and it carries no account number, which is why its own catalogue entry records it as kept and leaves '
        . 'the removal to the database. Nothing of anybody else\'s is reached: a row belongs to exactly one '
        . 'enrolment, and an enrolment to exactly one person.',
];

// A delete after which the database EMPTIES a link on a kept table's rows.
// "deleted table -> kept table.column" => why it is right.
const EMPTIED_LINKS_ON_KEPT_TABLES = [
    'tblPledges -> tblGivingEntry.pledgeID' => 'A pledge is a promise, about the person, and is deleted. The gifts given '
        . 'towards it are kept and lose only the link to it: each keeps its campaign, amount, date and method, so no total '
        . 'changes (section 3b proves it on a real gift).',
];

// 📁 A scratch folder to stand in for the portal's own. The giving-statement
//    step deletes files under PORTAL_ROOT, so it must never be the real one.
$scratchParent = getenv('SELFTEST_WEB_DIR') !== false ? (string) getenv('SELFTEST_WEB_DIR') : sys_get_temp_dir();
$scratch       = rtrim($scratchParent, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
    . 'gdpr-eraser-selftest-' . getmypid() . '-' . bin2hex(random_bytes(8));
$statementDir  = $scratch . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'giving'
    . DIRECTORY_SEPARATOR . 'statements' . DIRECTORY_SEPARATOR . '1';
if (mkdir($statementDir, 0700, true) === false) {
    echo "REFUSED — could not make the scratch folder {$scratch}. Nothing was checked.\n";
    exit(1);
}
define('PORTAL_ROOT', $scratch);

// 📬 Mailercloud (the erasure removes a person's contact from the outside list BEFORE their rows go, and
//    THROWS when it cannot). The made-up world holds a member row for the person, so the step needs a
//    key it can open and a web request that answers "removed": both made here, nothing is sent anywhere.
//    The key file and the two helpers are what bootstrap.php provides in the real portal.
mkdir($scratch . DIRECTORY_SEPARATOR . '_auth_keys', 0700, true);
file_put_contents($scratch . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'enc.key', 'selftest-mailercloud-key-for-erasure');
if (function_exists('encrypt_setting') === false) {
    function encrypt_setting(string $plain): string
    {
        $k = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key')));
        $n = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($n . sodium_crypto_secretbox($plain, $n, $k));
    }
    function decrypt_setting(string $enc): string
    {
        $k = sodium_hex2bin(hash('sha256', (string) file_get_contents(PORTAL_ROOT . '/_auth_keys/enc.key')));
        $r = base64_decode($enc, true);
        if ($r === false) {
            return '';
        }
        $p = sodium_crypto_secretbox_open(substr($r, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($r, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $k);

        return $p === false ? '' : $p;
    }
}

// Classes one by one, never through bootstrap.php: this test must not read
// the portal's real connection file or its encryption key.
$coreDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
require_once $coreDir . 'App.php';
require_once $coreDir . 'GivingRetention.php';
require_once $coreDir . 'GdprEraser.php';
// 🗣️ #1135: GdprEraser::inventory() puts each kind's plain words on its rows through DataKinds; no autoloader here.
require_once $coreDir . 'DataKinds.php';
// 🧑‍⚖️ #724: before a run changes anything, the erasure asks whether any line of
//    free text is still waiting for a person to decide about it. There is no
//    autoloader here, so without this line every run stops at that question
//    with "class not found" — which is what happened, and is why it is called
//    out rather than slipped into the list.
require_once $coreDir . 'ErasureReview.php';
// Since mail package M3 (#592) the erasure takes the person out of the mail
// queue, through this class. (The portal finds its classes by itself; this
// test names each one it needs.)
require_once $coreDir . 'MailQueue.php';
// 🔀 #1064 (D-199): an erasure and "what we hold about you" both ask which
//    accounts were merged into this one, through this class. No autoloader
//    here, so without it both stop with "class not found".
require_once $coreDir . 'AccountMerge.php';
// GdprEraser::fileRequest() asks PortalAddress for the address in the
// confirmation e-mail's link (#500). Without this line that call stops with
// "class not found".
require_once $coreDir . 'PortalAddress.php';
// For sections 11 to 13: the tax claim file and the statement list
// (Giving), the activity log the job writes to (Logger, which asks Site for
// the organisation), and the scheduled job's own code.
require_once $coreDir . 'Giving.php';
// #999 round 4: the two statement-refusal checks call Giving::statementHtml(),
// which, once past the erased-donor refusal, writes amounts through Currency.
// Without this line a deleted refusal made the test stop with "class not
// found" rather than fail the check that names the fault.
require_once $coreDir . 'Currency.php';
require_once $coreDir . 'Site.php';
require_once $coreDir . 'Logger.php';
require_once $coreDir . 'AnonymousCheckins.php';
// 🧾 The sweep empties webhook payloads past their period (#713) and asks
//    WebhookRetention how long that is. There is no autoloader here, so the
//    class has to be loaded by hand like the others above — without it the
//    whole run stops at the first line of the sweep that mentions it.
// ⚠️ THE SWEEP'S OWN DEPENDENCIES, IN ORDER. There is no autoloader here, so
//    requiring that file by hand means owning its whole chain — and this has
//    now bitten twice in one session, once for #713's WebhookRetention and
//    again for #714's TranscriptRetention. `_retention-sweep.php`'s header
//    lists what it needs; add to BOTH when the sweep gains a class.
require_once $coreDir . 'InstallationSettings.php';
require_once $coreDir . 'SettingLimit.php';
require_once $coreDir . 'WebhookRetention.php';
require_once $coreDir . 'TranscriptRetention.php';
// 🧒 #816: the registrations clear-out reads each organisation's period through
//    RegistrationRetention, which needs App and SettingLimit (both above).
require_once $coreDir . 'RegistrationRetention.php';
// 🧹 #721: the retention sweep removes part-written PDFs, and this test reads
//    `Pdf::PART_MARK` to build a fixture the way the real writer builds a name.
//    It has no dependencies of its own — dompdf is only touched by create().
require_once $coreDir . 'Pdf.php';
// 🕰️ #810: the registrations clear-out measures each event's period on the
//    event's OWN clock through `Events::nowOnItsOwnClock()`, which reads the
//    clock through `I18n` (Site is loaded above). This test calls
//    `run_retention_sweep()` and `preview_retention_counts()`, so it needs both.
require_once $coreDir . 'I18n.php';
require_once $coreDir . 'Events.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_apps' . DIRECTORY_SEPARATOR . 'cron'
    . DIRECTORY_SEPARATOR . '_retention-sweep.php';

use Portal\Core\App;
use Portal\Core\ErasureReview;
use Portal\Core\GdprEraser;
use Portal\Core\Giving;
use Portal\Core\GivingRetention;
use Portal\Core\Pdf;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
// `$mysqli` is a global on purpose: `App::db()` falls back to it.
$mysqli = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$mysqli->set_charset('utf8mb4');

// 🕰️ Where this installation keeps an organisation's time zone (#604). The
//    portal's start-up tells Site that from its settings; this test loads its
//    classes one by one, so it says so itself, as the three calendar-feed
//    tests do. Without it Site::timezone() answers UTC for every organisation
//    made below, and the checks on the "Confirmed on" date (sections 13 and
//    16), which is the organisation's OWN date, could not tell one
//    organisation's date from another's.
$zoneMark = $mysqli->query("SELECT settingValue FROM tblSettings WHERE settingKey = 'site.timezoneKeptAt' AND siteID IS NULL")->fetch_row();
\Portal\Core\Site::init($mysqli, ['site' => ['timezoneKeptAt' => (string) ($zoneMark[0] ?? '')]], 1);

$GLOBALS['ge_pass']     = 0;
$GLOBALS['ge_fail']     = 0;
$GLOBALS['ge_sections'] = [];
$GLOBALS['ge_triggers'] = [];
$GLOBALS['ge_files']    = [];
$GLOBALS['ge_dirs']     = [];
$GLOBALS['ge_family']   = 931000;
// 🧹 #1008: every account this run makes, by number, so the clean-up can take
//    each one away again (ge_removeAccounts()). Filled by ge_user(), the ONE
//    place this file makes an account.
$GLOBALS['ge_users']    = [];
$GLOBALS['ge_accounts_removed'] = null;

// 🧹 Whatever happens, take the planted triggers and the scratch files away.
//    Only files this run made are removed, by their exact names; the folders
//    are removed with rmdir(), which refuses a folder that is not empty.
register_shutdown_function(static function () use ($scratch): void {
    global $mysqli;
    // 🧹 #1008: the accounts too, on EVERY way out — a crash or a refusal
    //    included — not only the normal end. ge_finish() does it first and
    //    this does nothing when it already has (it runs once).
    try {
        ge_removeAccounts();
    } catch (Throwable $ignored) {
        echo "  ! the accounts this run made could not all be removed; numbers 920000 and up may be left.\n";
    }
    foreach ($GLOBALS['ge_triggers'] as $trigger) {
        try {
            $mysqli->query('DROP TRIGGER IF EXISTS `' . $trigger . '`');
        } catch (Throwable $ignored) {
            // The database is a throwaway; nothing more can be done here.
        }
    }
    foreach ($GLOBALS['ge_files'] as $file) {
        if (is_file($file) === true) {
            @unlink($file);
        }
    }
    // Folders this run made for photos (section 7d makes one read-only, and
    // it may still be if the run stopped there). Newest first; rmdir() only
    // removes a folder that is empty.
    foreach (array_reverse($GLOBALS['ge_dirs']) as $dir) {
        if (is_dir($dir) === true) {
            @chmod($dir, 0700);
            foreach ($GLOBALS['ge_files'] as $file) {
                if (is_file($file) === true) {
                    @unlink($file);
                }
            }
            @rmdir($dir);
        }
    }
    $statements = $scratch . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'giving'
        . DIRECTORY_SEPARATOR . 'statements';
    // Section 7b's folder may still be read-only if the run stopped there.
    if (is_dir($statements . DIRECTORY_SEPARATOR . '2') === true) {
        @chmod($statements . DIRECTORY_SEPARATOR . '2', 0700);
        foreach ($GLOBALS['ge_files'] as $file) {
            if (is_file($file) === true) {
                @unlink($file);
            }
        }
        @rmdir($statements . DIRECTORY_SEPARATOR . '2');
    }
    $dir = $statements . DIRECTORY_SEPARATOR . '1';
    while (strlen($dir) >= strlen($scratch)) {
        @rmdir($dir);
        $dir = dirname($dir);
    }
});

// =============================================================================
// 🛠️ Small helpers
// =============================================================================

function ge_ok(string $label, bool $passed, string $detail = ''): void
{
    if ($passed === true) {
        $GLOBALS['ge_pass']++;
        echo 'PASS — ' . $label . "\n";

        return;
    }
    $GLOBALS['ge_fail']++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . mb_substr($detail, 0, 1500)) . "\n";
}

function ge_section(string $number, string $title): void
{
    $GLOBALS['ge_sections'][$number] = true;
    echo "\n== " . $number . '. ' . $title . "\n";
}

/**
 * 🧹 #1008: take away every account this run made, and every row that names
 * one of them, then say how many accounts are still there (0 when it worked).
 *
 * WHAT WAS WRONG. Nothing removed them. The run left its made-up people in the
 * database — 144 of them from section 23's table alone (920800-920943), 24 of
 * those with NO name — and on a test database shared with another self-test,
 * `admin/sites/users.php` then threw part-way through its list on a nameless
 * account (the page half is fixed there), failing that other test's
 * error-log check. A test must leave behind nothing it made.
 *
 * WHICH ROWS. Every column that names an account: each column with a link to
 * `tblUsers`.`userID` (read from `information_schema`, never typed here, so a
 * new table is covered without anybody remembering it), and each column called
 * `userID`, which several tables carry with no link declared. Then the
 * accounts themselves. Only rows naming THIS RUN'S numbers are touched — they
 * are all 920000 or higher, far above anything the install script seeds — so
 * a seeded row is never removed. The links are switched off for the deletes
 * because the order among dozens of tables cannot be worked out by hand; the
 * database is a throwaway (the name check at the top refuses anything else).
 *
 * WHAT IT DOES NOT REMOVE, said plainly: rows this run made that name no
 * account in either of those ways (an organisation made for a section, a
 * setting, a category), and a row naming an account only in a column with no
 * declared link and another name (`donorID`, say). Those name nobody who still
 * exists once the account is gone. #1008 is about the accounts.
 *
 * Runs once: a second call (the shutdown function, after ge_finish()) answers
 * the first call's count.
 */
function ge_removeAccounts(): int
{
    global $mysqli;
    if (is_int($GLOBALS['ge_accounts_removed'] ?? null) === true) {
        return $GLOBALS['ge_accounts_removed'];
    }
    $ids = array_values(array_unique(array_map('intval', $GLOBALS['ge_users'] ?? [])));
    if ($ids === []) {
        return $GLOBALS['ge_accounts_removed'] = 0;
    }
    // Whole numbers only, from this file's own constants: safe to write into the statement.
    $list = implode(',', $ids);
    $columns = ge_q(
        'SELECT DISTINCT k.`TABLE_NAME` AS `t`, k.`COLUMN_NAME` AS `c` '
        . 'FROM `information_schema`.`KEY_COLUMN_USAGE` k '
        . 'JOIN `information_schema`.`TABLES` tb ON tb.`TABLE_SCHEMA` = k.`TABLE_SCHEMA` AND tb.`TABLE_NAME` = k.`TABLE_NAME` AND tb.`TABLE_TYPE` = \'BASE TABLE\' '
        . 'WHERE k.`TABLE_SCHEMA` = DATABASE() AND k.`REFERENCED_TABLE_NAME` = \'tblUsers\' AND k.`REFERENCED_COLUMN_NAME` = \'userID\' '
        . 'UNION '
        . 'SELECT c.`TABLE_NAME`, c.`COLUMN_NAME` FROM `information_schema`.`COLUMNS` c '
        . 'JOIN `information_schema`.`TABLES` tb ON tb.`TABLE_SCHEMA` = c.`TABLE_SCHEMA` AND tb.`TABLE_NAME` = c.`TABLE_NAME` AND tb.`TABLE_TYPE` = \'BASE TABLE\' '
        . 'WHERE c.`TABLE_SCHEMA` = DATABASE() AND c.`COLUMN_NAME` = \'userID\' AND c.`TABLE_NAME` <> \'tblUsers\''
    );
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
    try {
        foreach ($columns as $col) {
            $mysqli->query('DELETE FROM `' . str_replace('`', '', (string) $col['t']) . '` WHERE `'
                . str_replace('`', '', (string) $col['c']) . '` IN (' . $list . ')');
        }
        $mysqli->query('DELETE FROM `tblUsers` WHERE `userID` IN (' . $list . ')');
    } finally {
        $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
    }
    $left = (int) (ge_q('SELECT COUNT(*) AS `n` FROM `tblUsers` WHERE `userID` IN (' . $list . ')')[0]['n'] ?? -1);
    // Worded to be true either way: it says what was ASKED and what is still there.
    echo "\nClean-up (#1008): this run made " . count($ids) . ' accounts; the deletes were run for each and every row naming one; '
        . $left . " of them still in the database afterwards.\n";

    return $GLOBALS['ge_accounts_removed'] = $left;
}

/** The end: exit 0 only when everything ran and nothing failed. */
function ge_finish(): never
{
    // 🧹 #1008: the accounts this run made go BEFORE the verdict, so a clean-up
    //    that leaves any behind is a failed run rather than a line nobody reads.
    //    Not counted among EXPECTED_CHECKS: it is about the test, not the portal.
    $accountsLeft = ge_removeAccounts();
    $ran = $GLOBALS['ge_pass'] + $GLOBALS['ge_fail'];
    echo "\n" . $GLOBALS['ge_pass'] . ' passed, ' . $GLOBALS['ge_fail'] . ' failed, ' . $ran . ' ran of '
        . EXPECTED_CHECKS . " expected.\n";
    $bad     = false;
    $missing = array_values(array_diff(REQUIRED_SECTIONS, array_map('strval', array_keys($GLOBALS['ge_sections']))));
    if ($missing !== []) {
        echo 'FAIL — these sections never ran: ' . implode(', ', $missing) . ". A skipped section never reads as a pass.\n";
        $bad = true;
    }
    if ($ran !== EXPECTED_CHECKS) {
        echo 'FAIL — ' . $ran . ' checks ran, but this file expects exactly ' . EXPECTED_CHECKS . ".\n";
        $bad = true;
    }
    if ($GLOBALS['ge_fail'] > 0) {
        echo 'FAIL — ' . $GLOBALS['ge_fail'] . " check(s) failed.\n";
        $bad = true;
    }
    if ($accountsLeft !== 0) {
        echo 'FAIL — the clean-up left ' . $accountsLeft . " of this run's accounts in the database (#1008).\n";
        $bad = true;
    }
    if ($bad === true) {
        exit(1);
    }
    echo 'PASS — all ' . $GLOBALS['ge_pass'] . " checks passed and every section ran.\n";
    exit(0);
}

/** Run a statement with bound values and return its rows (if it has any). */
function ge_q(string $sql, string $types = '', array $params = []): array
{
    global $mysqli;
    $stmt = $mysqli->prepare($sql);
    if ($types !== '') {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    $rows   = $result === false ? [] : $result->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    return $rows;
}

function ge_one(string $sql, string $types = '', array $params = []): ?array
{
    return ge_q($sql, $types, $params)[0] ?? null;
}

/** A table's columns, as the database describes them. Remembered. */
function ge_columns(string $table): array
{
    static $seen = [];
    if (isset($seen[$table]) === false) {
        $seen[$table] = ge_q(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, COLUMN_TYPE AS fullType, IS_NULLABLE AS nullable, '
            . 'CHARACTER_MAXIMUM_LENGTH AS maxLen, EXTRA AS extra FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            's',
            [$table]
        );
    }

    return $seen[$table];
}

function ge_isNullable(string $table, string $column): bool
{
    foreach (ge_columns($table) as $col) {
        if ($col['name'] === $column) {
            return $col['nullable'] === 'YES';
        }
    }

    return false;
}

/** A table's primary-key columns, in order. Empty when it has none. */
function ge_pk(string $table): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (ge_q(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE "
            . "WHERE TABLE_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'PRIMARY' ORDER BY TABLE_NAME, ORDINAL_POSITION"
        ) as $row) {
            $all[$row['t']][] = $row['c'];
        }
    }

    return $all[$table] ?? [];
}

/**
 * The columns of a table that name a person: every name on GdprEraser's one
 * list, every column the database itself links to an account, and every
 * integer column whose NAME has the shape of a person column. The second and
 * third matter: they are how this test notices a person column the list
 * forgot, linked by the database or not.
 */
function ge_personColumns(string $table): array
{
    static $fk = null;
    if ($fk === null) {
        $fk = [];
        foreach (ge_q(
            "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE "
            . "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tblUsers' AND REFERENCED_COLUMN_NAME = 'userID'"
        ) as $row) {
            $fk[$row['t']][] = $row['c'];
        }
    }
    $names = [];
    foreach (ge_columns($table) as $col) {
        $looksLikeOne = in_array(strtolower((string) $col['type']), ['int', 'bigint', 'mediumint'], true) === true
            && preg_match(PERSON_COLUMN_SHAPE, (string) $col['name']) === 1
            && isset(LOOKS_LIKE_A_PERSON_COLUMN_AND_IS_NOT[$table . '.' . $col['name']]) === false;
        if (in_array($col['name'], GdprEraser::LINK_COLUMNS, true) === true
            || in_array($col['name'], $fk[$table] ?? [], true) === true
            || $looksLikeOne === true
        ) {
            $names[] = $col['name'];
        }
    }

    return $names;
}

/** A value that fits a column, made from a number unique to the row. */
function ge_value(array $col, int $family): mixed
{
    $type = strtolower((string) $col['type']);
    switch ($type) {
        case 'int':
        case 'bigint':
        case 'mediumint':
            return $family;
        case 'smallint':
            return ($family % 30000) + 1;
        case 'tinyint':
            return 1;
        case 'decimal':
        case 'float':
        case 'double':
            return 1;
        case 'year':
            return 2026;
        case 'enum':
        case 'set':
            if (preg_match("/^(?:enum|set)\\('((?:[^']|'')*)'/", (string) $col['fullType'], $m) === 1) {
                return str_replace("''", "'", $m[1]);
            }
            throw new RuntimeException('could not read the allowed values of ' . $col['name']);
        case 'char':
        case 'varchar':
        case 'tinytext':
        case 'text':
        case 'mediumtext':
        case 'longtext':
            // The digits reversed, so even a two-letter column differs from
            // row to row and a unique key on a short column is not tripped.
            return substr(strrev((string) $family) . '-selftest', 0, max(1, min(40, (int) ($col['maxLen'] ?? 40))));
        case 'json':
            return '{}';
        case 'date':
            return '2026-01-15';
        case 'datetime':
        case 'timestamp':
            return '2026-01-15 10:00:00';
        case 'time':
            return '10:00:00';
        case 'binary':
        case 'varbinary':
        case 'tinyblob':
        case 'blob':
        case 'mediumblob':
        case 'longblob':
            return 'x';
        default:
            throw new RuntimeException('no made-up value for a column of type ' . $type . ' (' . $col['name'] . ')');
    }
}

/**
 * Insert one made-up row and return its key.
 *
 * Every column is filled, including the ones allowed to be empty, so that
 * "this row is unchanged" compares real content. If the database refuses that
 * (a rule this file cannot guess), it tries once more with the optional
 * columns left empty; a second refusal is thrown, never skipped.
 *
 * @param array<string, int>   $people Person column => whose number goes in it.
 * @param array<string, mixed> $fixed  Columns given an exact value.
 * @param int                  $other  The number for person columns not in $people.
 *
 * @return array{table: string, key: array<string, mixed>}
 */
function ge_insert(string $table, array $people, array $fixed = [], int $other = D): array
{
    global $mysqli;
    $family = ++$GLOBALS['ge_family'];
    $person = ge_personColumns($table);

    // 🧑‍⚖️ #724: the columns a PERSON has to decide about are left empty here, on
    //    purpose, and the reason is worth knowing. An erasure refuses to run at
    //    all while one of them holds text nobody has decided about — so filling
    //    them would make EVERY run in this file refuse, which is what happened
    //    when this line was not here: 75 of 267 checks went red at once. A
    //    person with no such free text anywhere is an ordinary state, so the
    //    world stays realistic; what it no longer covers is the review itself,
    //    and that has its own test (tools/erasure-review-selftest.php, which
    //    proves both the refusal and the close after every line is decided).
    //    Read from the catalogue through ErasureReview, never listed again here.
    //    A test that wants a value in one of them still gets it: `$fixed` wins.
    $reviewable = ErasureReview::markedColumns()[$table] ?? [];

    $build = static function (bool $fillOptional) use ($table, $people, $fixed, $other, $family, $person, $reviewable): array {
        $row = [];
        foreach (ge_columns($table) as $col) {
            $name = (string) $col['name'];
            if (stripos((string) $col['extra'], 'GENERATED') !== false) {
                continue;
            }
            if (array_key_exists($name, $fixed) === true) {
                $row[$name] = $fixed[$name];
            } elseif (in_array($name, $person, true) === true) {
                $row[$name] = $people[$name] ?? $other;
            } elseif (isset($reviewable[$name]) === true && $col['nullable'] === 'YES') {
                $row[$name] = null;
            } elseif ($table === 'tblGivingEntry' && $name === 'refundedAt') {
                // A made-up gift is an ordinary one. A date in this column means
                // the payment was refunded, which takes the gift out of the tax
                // claim file and the statement list, so filling it like any other
                // optional column would leave those checks nothing to find.
                $row[$name] = null;
            } elseif ($fillOptional === false && $col['nullable'] === 'YES') {
                $row[$name] = null;
            } else {
                $row[$name] = ge_value($col, $family);
            }
        }

        return $row;
    };

    $problem = null;
    foreach ([true, false] as $fillOptional) {
        $row = $build($fillOptional);
        $sql = 'INSERT INTO `' . $table . '` (`' . implode('`, `', array_keys($row)) . '`) VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')';
        try {
            $stmt   = $mysqli->prepare($sql);
            $values = array_values($row);
            $stmt->bind_param(str_repeat('s', count($values)), ...$values);
            $stmt->execute();
            $stmt->close();

            $key = [];
            foreach (ge_pk($table) as $pkCol) {
                $key[$pkCol] = $row[$pkCol];
            }
            if ($key === []) {
                throw new RuntimeException($table . ' has no primary key, so its made-up row cannot be found again');
            }

            return ['table' => $table, 'key' => $key];
        } catch (mysqli_sql_exception $e) {
            $problem = $e;
        }
    }
    throw $problem;
}

/**
 * Give a made-up row the parent rows its foreign keys point at.
 *
 * Needed for the rows the erasure UPDATES. The first version of this test
 * left them without parents and two steps failed: emptying
 * `tblEventAttendance.userID` was refused because of the EVENT link. The
 * person column is part of a unique key that begins with the event number,
 * the database uses that key to police the event link, and so changing the
 * person makes it look the event up again. In a real database the event is
 * always there. Here it has to be put there.
 *
 * Links to an account, and links that include a person column, are left
 * alone: the people already exist, and a made-up membership for the erased
 * person would itself be found and deleted by another instruction.
 */
function ge_ensureParents(array $ref): void
{
    static $links = null;
    if ($links === null) {
        $links = [];
        foreach (ge_q(
            "SELECT TABLE_NAME AS t, CONSTRAINT_NAME AS k, COLUMN_NAME AS c, REFERENCED_TABLE_NAME AS pt, REFERENCED_COLUMN_NAME AS pc "
            . "FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL "
            . "ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION"
        ) as $row) {
            $links[$row['t']][$row['k']]['parent']          = $row['pt'];
            $links[$row['t']][$row['k']]['cols'][$row['c']] = $row['pc'];
        }
    }
    $row    = ge_row($ref);
    $people = ge_personColumns($ref['table']);
    foreach ($links[$ref['table']] ?? [] as $link) {
        if ($link['parent'] === 'tblUsers' || array_intersect(array_keys($link['cols']), $people) !== []) {
            continue;
        }
        $fixed = [];
        foreach ($link['cols'] as $childCol => $parentCol) {
            if ($row[$childCol] === null) {
                continue 2;
            }
            $fixed[$parentCol] = $row[$childCol];
        }
        $where = implode(' AND ', array_map(static fn (string $c): string => '`' . $c . '` = ?', array_keys($fixed)));
        if (ge_one('SELECT 1 FROM `' . $link['parent'] . '` WHERE ' . $where, str_repeat('s', count($fixed)), array_values($fixed)) === null) {
            // Any person named on a parent row is the administrator, who is
            // never erased, so no instruction can find the parent.
            ge_insert($link['parent'], [], $fixed, ADMIN);
        }
    }
}

/** One row by its key, or null when it is gone. */
function ge_row(array $ref): ?array
{
    $where = [];
    foreach (array_keys($ref['key']) as $col) {
        $where[] = '`' . $col . '` = ?';
    }

    return ge_one(
        'SELECT * FROM `' . $ref['table'] . '` WHERE ' . implode(' AND ', $where),
        str_repeat('s', count($ref['key'])),
        array_values($ref['key'])
    );
}

function ge_keyText(string $table, array $key): string
{
    return $table . '#' . implode('|', array_map('strval', array_values($key)));
}

/**
 * A fingerprint of EVERY row of EVERY table in the database.
 *
 * @return array<string, string> "table#key" => fingerprint of the row.
 */
function ge_snapshot(): array
{
    global $mysqli;
    $prints = [];
    $tables = ge_q("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'");
    foreach ($tables as $one) {
        $table  = (string) $one['t'];
        $pk     = ge_pk($table);
        $result = $mysqli->query('SELECT * FROM `' . $table . '`');
        while ($row = $result->fetch_assoc()) {
            $print = sha1(serialize($row));
            // A table with no primary key is keyed on the whole row, so a
            // change to it shows up as one row gone and another arrived.
            $key = $pk === [] ? [$print] : array_intersect_key($row, array_flip($pk));
            $prints[ge_keyText($table, $key)] = $print;
        }
        $result->free();
    }

    return $prints;
}

/**
 * What differs between two fingerprints of the database, leaving out the rows
 * that were allowed to change.
 *
 * @param array<string, true> $allowed "table#key" of rows that may change or go.
 *
 * @return string[] One line per row that changed and should not have.
 */
function ge_unexpectedChanges(array $before, array $after, array $allowed): array
{
    $problems = [];
    foreach ($before as $key => $print) {
        if (isset($allowed[$key]) === true) {
            continue;
        }
        if (isset($after[$key]) === false) {
            $problems[] = $key . ' was DELETED';
        } elseif ($after[$key] !== $print) {
            $problems[] = $key . ' was CHANGED';
        }
    }
    foreach ($after as $key => $print) {
        if (isset($before[$key]) === false && isset($allowed[$key]) === false
            && str_starts_with($key, 'tblErasureAudit#') === false
        ) {
            $problems[] = $key . ' was ADDED';
        }
    }

    return $problems;
}

/**
 * Make a file under the scratch portal folder, and remember it (and any folder
 * made for it) so the end of the run takes it away again.
 *
 * @param string $relative Where, below PORTAL_ROOT, with forward slashes.
 */
function ge_file(string $relative, string $content = 'made-up image'): string
{
    $path = PORTAL_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
    $dir  = dirname($path);
    $made = [];
    while (is_dir($dir) === false) {
        $made[] = $dir;
        $dir    = dirname($dir);
    }
    foreach (array_reverse($made) as $one) {
        mkdir($one, 0700);
        $GLOBALS['ge_dirs'][] = $one;
    }
    file_put_contents($path, $content);
    $GLOBALS['ge_files'][] = $path;

    return $path;
}

/**
 * Insert a made-up row whose links are REAL: the columns given in $fixed point
 * at rows that exist, and every other link gets a parent made for it.
 */
function ge_linked(string $table, array $people, array $fixed = [], int $other = D): array
{
    $ref = ge_insert($table, $people, $fixed, $other);
    ge_ensureParents($ref);

    return $ref;
}

/** The first (usually only) key value of a tracked row. */
function ge_id(array $ref): int
{
    return (int) array_values($ref['key'])[0];
}

/**
 * Is a row the same as it was, apart from the columns named?
 * `updatedAt` is stamped by the database itself and never counts.
 */
function ge_same(?array $was, ?array $now, array $except = []): bool
{
    if ($was === null || $now === null) {
        return false;
    }
    foreach ($now as $name => $value) {
        if ($name !== 'updatedAt' && in_array($name, $except, true) === false && $value !== $was[$name]) {
            return false;
        }
    }

    return true;
}

/** Plant a trigger, remembering it so it is always taken away again. */
function ge_trigger(string $name, string $sql): void
{
    global $mysqli;
    $GLOBALS['ge_triggers'][] = $name;
    $mysqli->query('DROP TRIGGER IF EXISTS `' . $name . '`');
    $mysqli->query($sql);
}

function ge_dropTrigger(string $name): void
{
    global $mysqli;
    $mysqli->query('DROP TRIGGER IF EXISTS `' . $name . '`');
}

function ge_user(int $id, string $name, string $email): void
{
    // 🧹 #1008: remembered, so the clean-up can take it away again.
    $GLOBALS['ge_users'][] = $id;
    ge_insert('tblUsers', [], [
        'userID' => $id, 'fullName' => $name, 'emailAddress' => $email, 'isActive' => 1, 'isAdmin' => 0, 'isRootAdmin' => 0,
    ]);
}

function ge_request(int $requestId, ?int $userId, string $email, string $name, string $status, ?string $notes = null): void
{
    ge_q(
        'INSERT INTO tblErasureRequest (requestID, siteID, userID, subjectEmail, subjectName, confirmToken, status, dueBy, notes) '
        . 'VALUES (?, 1, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 MONTH), ?)',
        'iisssss',
        [$requestId, $userId, $email, $name, $status === 'pending_confirmation' ? str_repeat('a', 64) : null, $status, $notes]
    );
}

function ge_audit(int $requestId): array
{
    return ge_q('SELECT auditID, action, tableName, recordKey, details FROM tblErasureAudit WHERE requestID = ? ORDER BY auditID', 'i', [$requestId]);
}

/**
 * Build the made-up world for one person: one row for every instruction.
 *
 * @return array{person: int, email: string, instructions: array, rows: array, allowed: array<string, true>, demo: array, emailLog: array}
 */
/**
 * 📬 Give every organisation that holds a made-up Mailercloud member row a setup with a key the step can
 * open, and make the outside request answer "removed". Called after each world is built.
 */
function ge_mailercloudStandIn(): void
{
    global $mysqli;
    foreach (['SecretSettings', 'SafeFetch', 'Mailercloud'] as $needed) {
        if (class_exists('Portal\\Core\\' . $needed) === false) {
            require_once dirname(__DIR__) . '/web/_core/' . $needed . '.php';
        }
    }
    \Portal\Core\Mailercloud::useTransportForTests(static fn (string $m, string $u, string $b, string $k): array => ['ok' => true, 'status' => 200]);
    $sealed = \Portal\Core\SecretSettings::seal('k-0123456789abcdefghij');
    if ($sealed === null) {
        throw new RuntimeException('the self-test could not seal a Mailercloud key');
    }
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
    foreach (ge_q('SELECT DISTINCT siteID FROM tblMailercloudMember') as $one) {
        $site = (int) $one['siteID'];
        $stmt = $mysqli->prepare("INSERT INTO tblMailercloudSetup (siteID, isActive, apiKeySealed, listId) VALUES (?, 1, ?, 'list_selftest') ON DUPLICATE KEY UPDATE apiKeySealed = VALUES(apiKeySealed)");
        $stmt->bind_param('is', $site, $sealed);
        $stmt->execute();
        $stmt->close();
    }
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
}

function ge_buildWorld(int $person, string $email, string $name): array
{
    global $mysqli;
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');

    ge_user($person, $name, $email);
    $allowed = [ge_keyText('tblUsers', ['userID' => $person]) => true];

    $instructions = GdprEraser::catalogue();

    $rows = [];
    foreach ($instructions as $i => $instruction) {
        $table  = (string) $instruction['table'];
        $col    = (string) $instruction['userCol'];
        $action = (string) $instruction['action'];
        if ($table === 'tblUsers') {
            // The account row itself was made above.
            $rows[] = ['i' => $i, 'kind' => 'R1', 'ref' => ['table' => 'tblUsers', 'key' => ['userID' => $person]]];
            continue;
        }

        // R1: the row the instruction should find. Every OTHER person column
        // on it names D, so "only this person's own number goes" is tested on
        // every table that can name two people.
        $ref    = ge_insert($table, $col === '' ? [] : [$col => $person]);
        $rows[] = ['i' => $i, 'kind' => 'R1', 'ref' => $ref];
        if ($action !== 'retain') {
            $allowed[ge_keyText($table, $ref['key'])] = true;
        }
        if ($action === 'anonymise') {
            ge_ensureParents($ref);
        }
        // Roll-out package A2b. The giving-records step writes a kept row
        // for each organisation that keeps something, and that row links to
        // the organisation - so the made-up giving rows need a real one
        // behind them, as real giving rows always have. And the made-up gift
        // is NOT a kept gift (nothing at its organisation covers it), so it
        // loses its donor even though its instruction says "keep".
        if (in_array($table, ['tblGivingEntry', 'tblGiftAidDeclaration', 'tblGivingStatementLog'], true) === true) {
            ge_ensureParents($ref);
        }
        if (($table === 'tblGivingEntry' && $col === 'donorID') || ($table === 'tblCountEnvelopes' && $col === 'giverID')) {
            $allowed[ge_keyText($table, $ref['key'])] = true;
        }
    }

    // R2: a row naming the person in EVERY column its table has an "empty it"
    // instruction for (a task both given to them and created by them). Each
    // instruction must empty its own column on it, and the row must stay.
    //
    // CHANGED on 11 October 2026 (#492). R2 used to be made only for a table
    // with ONE instruction that emptied a second column "in passing". No
    // instruction does that any more (tools/gdpr-coverage-selftest.php fails
    // if one does): every person column has an instruction of its own, so R2
    // is now made for every table with two or more of them. Tables that also
    // delete or keep on a column are left out: the row would be deleted, or
    // would have to stay untouched, before the others ever looked at it.
    // A unique key may forbid the extra row; that is the one case skipped,
    // and section 3 checks enough of them were made.
    $emptied = [];
    $mixed   = [];
    foreach ($instructions as $i => $instruction) {
        $table = (string) $instruction['table'];
        if ((string) $instruction['action'] === 'anonymise' && $table !== 'tblUsers') {
            $emptied[$table][$i] = (string) $instruction['userCol'];
        } else {
            $mixed[$table] = true;
        }
    }
    $extra = [];
    foreach ($emptied as $table => $columns) {
        if (count($columns) < 2 || isset($mixed[$table]) === true) {
            continue;
        }
        try {
            $ref2   = ge_insert($table, array_fill_keys(array_values($columns), $person));
            $rows[] = ['i' => (int) array_key_first($columns), 'kind' => 'R2', 'ref' => $ref2, 'cols' => array_values($columns)];
            $allowed[ge_keyText($table, $ref2['key'])] = true;
            ge_ensureParents($ref2);
            // Every one of those instructions will report this row, so the
            // audit check has to count it for each of them.
            $extra[] = array_merge((array) ge_row($ref2), ['__table' => $table]);
        } catch (mysqli_sql_exception $e) {
            if ((int) $e->getCode() !== 1062) {
                throw $e;
            }
        }
    }

    // 🧬 #709: MAKE THE PARENT LINK REAL, or the one instruction that matches
    //    through another table is exercised by nothing here.
    //
    //    A parent-matched instruction finds its rows by looking the subject up
    //    one table higher - a pastoral visit's notes are reached through
    //    `tblCareCase.personUserID`, because the only account numbers on the
    //    visit itself are the WORKERS who dealt with it. Every made-up row is
    //    built generically, and `ge_ensureParents()` gives it a parent whose
    //    person columns name the ADMINISTRATOR (who is never erased), so the
    //    look-up found nothing and the step reported "nothing held for this
    //    person". That is the harness being honest, not the engine being
    //    wrong - but it left the feature covered by no check in this file.
    //
    //    So the child's row is pointed at the row the PARENT's own instruction
    //    already made for this person. Nothing new is inserted: that row
    //    exists, belongs to the person, is already in `$allowed` and is
    //    already counted by the audit check. The made-up parent that
    //    `ge_ensureParents()` created is simply left orphaned, and it names
    //    only the administrator, so no instruction finds it and check 4
    //    ("nothing else in the whole database changed") still holds.
    //
    //    WHAT THIS BUYS, and it is the valuable part: the ORDER is now proved
    //    by behaviour here as well as by position in the coverage test. The
    //    parent's step empties the very column this look-up uses, so if the
    //    parent-matched instruction were moved below it, these rows would come
    //    back with their notes intact and section 3 would go red.
    $viaByIndex = [];
    foreach ($instructions as $i => $instruction) {
        if (isset($instruction['subjectVia']) === true) {
            $viaByIndex[$i] = (array) $instruction['subjectVia'];
        }
    }
    $viaRowsFor = [];
    foreach ($viaByIndex as $viaIndex => $via) {
        $childTable = (string) $instructions[$viaIndex]['table'];
        // The parent row this person already has, found by the instruction
        // that made it rather than by guessing at a key.
        $parentKeyValue = null;
        foreach ($rows as $tracked) {
            $of = $instructions[$tracked['i']];
            if ((string) $of['table'] === (string) $via['parent']
                && (string) $of['userCol'] === (string) $via['personCol']
                && $tracked['kind'] === 'R1'
            ) {
                $parentKeyValue = $tracked['ref']['key'][(string) $via['parentKey']] ?? null;
            }
        }
        if ($parentKeyValue === null) {
            throw new RuntimeException(
                $childTable . ' matches through `' . (string) $via['parent'] . '`.`' . (string) $via['personCol']
                . '`, but this test has no row of that table for the person - so the instruction could not be '
                . 'exercised and a silent pass would mean nothing. Give the parent an instruction that matches '
                . 'on that column, or fix this.'
            );
        }
        // ⚠️ ONLY THIS INSTRUCTION'S OWN ROWS. `tblCareVisit` carries three
        //    instructions, and the other two have rows of their own whose
        //    notes must stay exactly as they are - that is what proves the via
        //    step empties the notes and the other two steps do not. Pointing
        //    every row of the table at the person's case made all three look
        //    alike and turned three by-name checks red.
        foreach ($rows as $tracked) {
            if ($tracked['i'] !== $viaIndex || $tracked['ref']['table'] !== $childTable) {
                continue;
            }
            $where = implode(' AND ', array_map(
                static fn (string $c): string => '`' . $c . '` = ?',
                array_keys($tracked['ref']['key'])
            ));
            ge_q(
                'UPDATE `' . $childTable . '` SET `' . (string) $via['childCol'] . '` = ? WHERE ' . $where,
                str_repeat('s', 1 + count($tracked['ref']['key'])),
                array_merge([$parentKeyValue], array_values($tracked['ref']['key']))
            );
        }

        // 📌 How many rows this step should report, counted NOW while the link
        //    is still there: the erasure empties the parent's own column, so
        //    after the run the question cannot be asked at all.
        //
        //    Written as an explicit join rather than by calling
        //    `GdprEraser::whereForEntry()`. Asking the code under test what it
        //    expects to find would make this agree with the code by
        //    construction, which is the shape that let a page test hold its
        //    own copy of a rule and pass on a change that broke the page.
        $viaRowsFor[$viaIndex] = (int) (ge_one(
            'SELECT COUNT(*) AS n FROM `' . $childTable . '` c INNER JOIN `' . (string) $via['parent'] . '` p '
            . 'ON p.`' . (string) $via['parentKey'] . '` = c.`' . (string) $via['childCol'] . '` '
            . 'WHERE p.`' . (string) $via['personCol'] . '` = ?',
            'i',
            [$person]
        )['n'] ?? -1);
    }

    // 🧪 The Demo Data page's list: two entries point at this person and go;
    //    an entry for an announcement that merely has the same NUMBER stays.
    $userSite = null;
    foreach ($rows as $row) {
        if ($row['ref']['table'] === 'tblUserSites' && (string) $instructions[$row['i']]['userCol'] === 'userID') {
            $userSite = (int) $row['ref']['key']['userSiteID'];
        }
    }
    $demo = [
        'account'      => ge_insert('tblDemoDataRegister', [], ['tableName' => 'tblUsers', 'rowID' => $person]),
        'membership'   => ge_insert('tblDemoDataRegister', [], ['tableName' => 'tblUserSites', 'rowID' => (int) $userSite]),
        'announcement' => ge_insert('tblDemoDataRegister', [], ['tableName' => 'tblAnnouncements', 'rowID' => $person]),
    ];
    $allowed[ge_keyText('tblDemoDataRegister', $demo['account']['key'])]    = true;
    $allowed[ge_keyText('tblDemoDataRegister', $demo['membership']['key'])] = true;

    // 📧 The send log: one message to this person and D together.
    $emailLog = ge_insert('tblEmailLog', [], ['toRecipients' => $email . ', dee.control@selftest.invalid']);
    $allowed[ge_keyText('tblEmailLog', $emailLog['key'])] = true;

    // 🧾 A rendered giving statement on disk.
    $file = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'giving' . DIRECTORY_SEPARATOR
        . 'statements' . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . 'statement-' . $person . '-2025.pdf';
    file_put_contents($file, 'made-up statement');
    $GLOBALS['ge_files'][] = $file;

    // 🧹 AND A PART-WRITTEN ONE, which is #721 (3 November 2026). `Pdf` writes
    //    under a temporary name and renames (#711), so a process killed in
    //    between leaves `statement-<person>-2025.pdf.part-…` behind — holding
    //    the donor's name, home address and every gift they have made. The old
    //    glob was `statement-<person>-*.pdf`, which did NOT match it, so an
    //    erasure request did not reach it.
    //
    //    Before #711 the same crash left a TRUNCATED `…-2025.pdf`, which DID
    //    match and was erased, so this was a narrow regression in erasure
    //    reach, taken in exchange for not destroying good files.
    $partFile = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'giving' . DIRECTORY_SEPARATOR
        . 'statements' . DIRECTORY_SEPARATOR . '1' . DIRECTORY_SEPARATOR . 'statement-' . $person
        . '-2024.pdf' . Pdf::PART_MARK . 'aabbccddeeff';
    file_put_contents($partFile, 'half a made-up statement');
    $GLOBALS['ge_files'][] = $partFile;
    $GLOBALS['ge_partStatement'][$person] = $partFile;

    // 🖼️ A photo file in the uploads folder, a picture address from single
    //    sign-on, a biography, and administrator rights: an erasure has to
    //    take all of them off the account.
    $photo = ge_file('_uploads/directory/' . $person . '.jpg');
    ge_q(
        "UPDATE tblUsers SET displayPhoto = ?, avatarPath = ?, displayBio = 'I have helped with the youth club since 2019.', "
        . 'isAdmin = 1, isRootAdmin = 1, totpEnabled = 1, totpLastStep = 59000000 WHERE userID = ?',
        'ssi',
        ['directory/' . $person . '.jpg', 'https://sso.selftest.invalid/photo/' . $person, $person]
    );

    // The kept giving-statement row has ONE column the erasure does empty
    // (the address it was mailed to), so that row is allowed to change; its
    // other columns are checked one by one in section 3.
    foreach ($rows as $row) {
        if ($row['ref']['table'] === 'tblGivingStatementLog') {
            $allowed[ge_keyText('tblGivingStatementLog', $row['ref']['key'])] = true;
        }
    }

    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

    // #1064 round 5: does the person have an address from before somebody else
    // changed it (D-200)? The made-up account row fills every column, so it
    // usually does, and the erasure then searches the mail queue and the send
    // log by that address too: two more steps, two more lines.
    // (The made-up row fills `earlierEmails` with text that is not a JSON list,
    // so this is usually 0: the merge test is what drives these steps.)
    $earlier = count(array_diff(\Portal\Core\AccountMerge::addressList(
        ge_one('SELECT earlierEmails AS e FROM tblUsers WHERE userID = ?', 'i', [$person])['e'] ?? null), [$email]));

    return ['person' => $person, 'email' => $email, 'instructions' => $instructions, 'rows' => $rows,
        'allowed' => $allowed, 'demo' => $demo, 'emailLog' => $emailLog, 'file' => $file, 'photo' => $photo,
        'linkedBefore' => $extra, 'viaRowsFor' => $viaRowsFor, 'earlier' => $earlier];
}

/**
 * 🤝 A small set of rows that really ARE linked to each other, around one
 *    person about to be erased: other people's records that the person
 *    worked on, and a few records that are the person's own.
 *
 * The loop in ge_buildWorld() gives every instruction a row, but each row
 * stands alone. This is what real data looks like: a visitor with follow-up
 * notes under it, a swap request on a rota slot, a gift towards a pledge.
 *
 * @return array{refs: array<string, array>, before: array<string, ?array>, mayChange: string[]}
 */
function ge_buildLinked(int $p): array
{
    global $mysqli;
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
    $r = [];

    // 🚶 Visitors. One is somebody else, followed up by the person. One is
    //    C, from before C had an account. One is the person themselves.
    $r['visitor']        = ge_linked('tblVisitor', ['assignedToID' => $p, 'createdByID' => D], ['convertedUserID' => null, 'fullName' => 'Vera Visitor']);
    $r['noteByPerson']   = ge_linked('tblVisitorContact', ['contactedByID' => $p], ['visitorID' => ge_id($r['visitor']), 'summary' => 'Rang Vera; she will come on Sunday.']);
    $r['noteByOther']    = ge_linked('tblVisitorContact', ['contactedByID' => D], ['visitorID' => ge_id($r['visitor']), 'summary' => 'Vera came with her sister.']);
    $r['visitorIsC']     = ge_linked('tblVisitor', ['assignedToID' => $p, 'createdByID' => $p, 'convertedUserID' => C], ['fullName' => 'Cal Control']);
    $r['visitorIsP']     = ge_linked('tblVisitor', ['assignedToID' => D, 'createdByID' => D, 'convertedUserID' => $p], ['fullName' => 'Pat Erased']);
    $r['noteAboutP']     = ge_linked('tblVisitorContact', ['contactedByID' => D], ['visitorID' => ge_id($r['visitorIsP']), 'summary' => 'Pat asked about joining.']);

    // 🕊️ A salvation card about C, given to the person to follow up.
    $r['card']           = ge_linked('tblSalvationCards', ['assignedToID' => $p], ['fullName' => 'Cal Control', 'email' => 'cal.control@selftest.invalid']);

    // ✅ Tasks: one given to the person, one the person created for C.
    $r['taskGiven']      = ge_linked('tblTasks', ['assignedToID' => $p, 'createdByID' => D], ['title' => 'Ring the plumber', 'parentTaskID' => null]);
    $r['taskMade']       = ge_linked('tblTasks', ['assignedToID' => C, 'createdByID' => $p], ['title' => 'Order the chairs', 'parentTaskID' => null]);

    // 📅 Rota: the person's own slot; C's slot, which the person set up; and
    //    three swap requests on C's slot.
    $r['slotOfPerson']   = ge_linked('tblRotaSlot', ['assignedToID' => $p, 'createdByID' => D]);
    $r['slotOfC']        = ge_linked('tblRotaSlot', ['assignedToID' => C, 'createdByID' => $p]);
    $r['swapWaiting']    = ge_linked('tblRotaSwapRequest', ['requestedByID' => C, 'targetUserID' => $p], ['slotID' => ge_id($r['slotOfC']), 'status' => 'pending', 'requestMessage' => 'Could you cover me?']);
    $r['swapAccepted']   = ge_linked('tblRotaSwapRequest', ['requestedByID' => D, 'targetUserID' => $p], ['slotID' => ge_id($r['slotOfC']), 'status' => 'accepted']);
    $r['swapOfOthers']   = ge_linked('tblRotaSwapRequest', ['requestedByID' => C, 'targetUserID' => D], ['slotID' => ge_id($r['slotOfC']), 'status' => 'pending']);

    // 🧒 C's child, checked in by C and checked OUT by the person.
    $r['child']          = ge_linked('tblKidProfiles', ['parentUserID' => C], ['fullName' => 'Kit Control']);
    // 🧾 #703 (D-111): a check-in carries both helpers' NAMES, read from their
    //    own accounts exactly as `kids/checkin-do.php` and `kids/checkout.php`
    //    write them (both driven over HTTP by erasure-pages-selftest.php).
    $helperName = static fn (int $id): string => (string) ge_one('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [$id])['fullName'];
    $r['checkin']        = ge_linked('tblKidCheckins', ['checkedInByID' => C, 'checkedOutByID' => $p], ['childID' => ge_id($r['child']), 'checkedInByName' => $helperName(C), 'checkedOutByName' => $helperName($p)]);
    // ...and one the person checked IN, somebody else checked out.
    $r['checkinByPerson'] = ge_linked('tblKidCheckins', ['checkedInByID' => $p, 'checkedOutByID' => D], ['childID' => ge_id($r['child']), 'checkedInByName' => $helperName($p), 'checkedOutByName' => $helperName(D)]);

    // 📝 A child's event registration that C submitted and the person only
    //    REVIEWED. It holds the child's medical details, and a registration
    //    is DELETED when whoever submitted it is erased - so it matters a
    //    great deal that reviewing one is not treated the same way.
    $r['registration']   = ge_linked('tblEventRegistrations', ['submittedByUserID' => C, 'reviewedByID' => $p], ['fullName' => 'Kit Control']);

    // 📝 #492 PART 3 (3 November 2026). Three people can be named on a
    //    registration and they mean three different things, so each of the two
    //    that matter here gets a ROW OF ITS OWN in which the erased person
    //    holds that ground AND NOTHING ELSE (#616's lesson: one account
    //    holding several grounds cannot tell them apart).
    //
    //    First: a registration the person TYPED IN for somebody else's child.
    //    This is the fault the issue was about. Until migration 246 the
    //    erasure deleted a registration found through `submittedByUserID`, so
    //    erasing this volunteer destroyed the child's record — the child's
    //    name, date of birth, allergies and medical notes — and that child's
    //    family had asked for nothing. It must now SURVIVE, losing only the
    //    volunteer's link to it.
    $r['registrationTyped'] = ge_linked('tblEventRegistrations', ['submittedByUserID' => $p, 'registeredForUserID' => C, 'reviewedByID' => D], [
        'fullName'     => 'Kit Control',
        'medicalNotes' => 'Carries an inhaler.',
        'parentPhone'  => '07700 900789',
    ]);

    //    Second, and the other way round: a registration that IS the person's
    //    own, which SOMEBODY ELSE typed in for them. It must be DELETED, which
    //    is what proves the delete follows the SUBJECT rather than the typist.
    //    Without this row the delete could be moved back on to
    //    `submittedByUserID` and the row above would then be the only thing
    //    that failed, which reads like one fault rather than two.
    $r['registrationOwn'] = ge_linked('tblEventRegistrations', ['submittedByUserID' => C, 'registeredForUserID' => $p, 'reviewedByID' => D], [
        'fullName'     => 'Pat Erased',
        'medicalNotes' => 'Allergic to penicillin.',
    ]);

    // 🫶 A pastoral case about C: one visit the person made, and one D made
    //    whose follow-up was given to the person.
    //
    //    🧾 #703 (D-016): each visit carries its visitor's NAME, read from the
    //    visitor's own account exactly as `_apps/care/visit-save.php` writes it
    //    (that writer is driven over HTTP by erasure-pages-selftest.php). A
    //    fixture in a state production cannot reach would prove nothing, so
    //    the name is the account's, not a made-up string.
    $nameOf = static fn (int $id): string => (string) ge_one('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [$id])['fullName'];
    $r['case']           = ge_linked('tblCareCase', ['personUserID' => C, 'openedByID' => D], ['openedByName' => $nameOf(D)]);
    // 🧾 #703 (D-110): a case about C that the PERSON opened. Kept whole, with
    //    their number AND name as the one who opened it.
    $r['caseOpened']     = ge_linked('tblCareCase', ['personUserID' => C, 'openedByID' => $p], ['openedByName' => $nameOf($p), 'summary' => 'Cal has been bereaved.']);
    $r['visitByPerson']  = ge_linked('tblCareVisit', ['visitedByID' => $p, 'followUpAssignedToID' => D], ['caseID' => ge_id($r['case']), 'notes' => 'Visited Cal at home.', 'visitedByName' => $nameOf($p)]);
    $r['visitFollowUp']  = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => $p], ['caseID' => ge_id($r['case']), 'notes' => 'Cal asked for a call next week.', 'visitedByName' => $nameOf(D)]);
    // 🛡️ #703 (D-016): a DBS check the person RECORDED, for C. Kept whole, with
    //    the person's number AND name as the one who recorded it.
    $r['dbsByPerson']    = ge_linked('tblDbsChecks', ['userID' => C, 'recordedByID' => $p], ['recordedByName' => $nameOf($p), 'notes' => 'Enhanced check seen in person.']);

    // 💷 Money. C's gift, C's Gift Aid declaration, C's expense claim with a
    //    payment the person entered. And the person's own: a pledge, a gift
    //    towards it, and a Gift Aid declaration.
    $r['giftOfC']        = ge_linked('tblGivingEntry', ['donorID' => C, 'recordedByID' => D], ['pledgeID' => null, 'campaignID' => null]);
    $r['giftAidOfC']     = ge_linked('tblGiftAidDeclaration', ['donorID' => C]);
    $r['claimOfC']       = ge_linked('tblExpenseClaims', ['userID' => C]);
    $r['payment']        = ge_linked('tblExpenseClaimPayments', ['paidByID' => $p], ['claimID' => ge_id($r['claimOfC'])]);
    $r['pledge']         = ge_linked('tblPledges', ['userID' => $p]);
    $pledge              = ge_row($r['pledge']);
    $r['giftToPledge']   = ge_linked('tblGivingEntry', ['donorID' => $p, 'recordedByID' => D], ['pledgeID' => ge_id($r['pledge']), 'campaignID' => (int) $pledge['campaignID']]);
    $r['giftAidOfPerson'] = ge_linked('tblGiftAidDeclaration', ['donorID' => $p]);

    // ✉️ Invitations: one the person ACCEPTED (it is how they joined, and it
    //    holds their own email address), and one they SENT to C.
    $r['inviteAccepted'] = ge_linked('tblInvitation', ['acceptedByID' => $p, 'createdByID' => D, 'revokedByID' => D], ['email' => 'pat.erased@selftest.invalid']);
    $r['inviteSent']     = ge_linked('tblInvitation', ['acceptedByID' => C, 'createdByID' => $p, 'revokedByID' => D], ['email' => 'cal.control@selftest.invalid']);

    // 📅 Two swap requests the person ASKED for, on their own slot: one still
    //    waiting for C's answer, one D accepted long ago.
    $r['swapAsked']      = ge_linked('tblRotaSwapRequest', ['requestedByID' => $p, 'targetUserID' => C], ['slotID' => ge_id($r['slotOfPerson']), 'status' => 'pending', 'requestMessage' => 'I am away that week.']);
    $r['swapAskedDone']  = ge_linked('tblRotaSwapRequest', ['requestedByID' => $p, 'targetUserID' => D], ['slotID' => ge_id($r['slotOfPerson']), 'status' => 'accepted']);

    // 🏠 A room booking the person made, still waiting for a decision.
    $r['booking']        = ge_linked('tblResourceBooking', ['bookedByID' => $p, 'approvedByID' => D], ['status' => 'pending', 'purpose' => 'Welcome team supper', 'declineReason' => 'Too close to the harvest supper.']);

    // 🏠 AND A BOOKING SOMEBODY ELSE MADE, which this person only APPROVED.
    //    This is the control that makes #723 provable rather than asserted.
    //    `bookedByID` moved out of ACTOR_COLUMNS so the booker's own words can
    //    be emptied; `approvedByID` STAYED an actor column, and if that ever
    //    changed, emptying on it would be a blanket `= NULL` over the purpose
    //    of every booking this person ever approved — a third party's record.
    //    Without this row the reclassification could be widened to both
    //    columns and every check would still pass.
    $r['bookingApproved'] = ge_linked('tblResourceBooking', ['bookedByID' => C, 'approvedByID' => $p], ['status' => 'approved', 'purpose' => 'Cal wants the hall for a baby shower', 'declineReason' => null]);

    // 📦 A LOAN THE PERSON BORROWED, with their own telephone number typed
    //    into the loan's "Contact details" box — which is what
    //    `assets/loan.php` really does, because only the three counterparty
    //    PICKERS are hidden and the box is shown for every kind of borrower.
    //    `counterpartyName` is left EMPTY here on purpose: a real loan names
    //    its counterparty by EITHER an account or that typed name and never
    //    both (`createLoanRequest()`'s switch), so filling both would be a
    //    state production cannot reach, and a fixture in such a state tests
    //    nothing (#694's lesson).
    $r['loanBorrowed'] = ge_linked('tblAssetLoans', ['counterpartyUserID' => $p, 'approvedByID' => D, 'requestedByID' => D], [
        'counterpartyType'    => 'user',
        'counterpartyName'    => null,
        'counterpartyContact' => '07700 900123',
        'status'              => 'returned',
        'notes'               => 'Borrowed the PA speaker for the youth weekend.',
    ]);

    // 🛡️ AND A LOAN SOMEBODY ELSE BORROWED, which this person only APPROVED.
    //    This is the control that makes #492 part 2 provable rather than
    //    asserted. `counterpartyUserID` moved out of ACTOR_COLUMNS so the
    //    borrower's own contact details can be emptied; `approvedByID` and
    //    `requestedByID` STAYED actor columns, and if that ever changed,
    //    emptying on one of them would be a blanket `= NULL` over the contact
    //    details of every loan this person ever approved — a third party's
    //    record. Without this row the reclassification could be widened to
    //    both columns and every check would still pass.
    $r['loanApproved'] = ge_linked('tblAssetLoans', ['counterpartyUserID' => C, 'approvedByID' => $p, 'requestedByID' => $p], [
        'counterpartyType'    => 'user',
        'counterpartyName'    => null,
        'counterpartyContact' => '07700 900456',
        'status'              => 'active',
        'notes'               => 'Cal has the projector until the end of term.',
    ]);

    // 🏷️ A loan to somebody OUTSIDE the organisation, with a typed name and
    //    their contact details, which this person approved. Nothing on the
    //    row links it to the erased person's account as a BORROWER, so the
    //    outside person's name and number must survive untouched — this is
    //    the case the catalogue's reason describes as unreachable, and it is
    //    the one a blanket emptying on `approvedByID` would destroy.
    //    The empty account number goes through `$fixed`, NEVER through the
    //    people list: `ge_insert()` reads that list as `$people[$name] ?? $other`
    //    and `null ?? D` is D, so a null asked for there silently becomes the
    //    second control's number.
    $r['loanOutside'] = ge_linked('tblAssetLoans', ['approvedByID' => $p, 'requestedByID' => D], [
        'counterpartyType'    => 'other',
        'counterpartyUserID'  => null,
        'counterpartyName'    => 'St Swithun\'s, next door',
        'counterpartyContact' => 'office@stswithuns.selftest.invalid',
        'status'              => 'returned',
        'notes'               => 'Lent them the gazebo for their fete.',
    ]);

    // 🎥 Zoom: the person's own connection with a meeting made through it,
    //    and a meeting the person made through C's connection.
    $r['zoomOfPerson']   = ge_linked('tblZoomAccount', ['userID' => $p]);
    $r['meetingViaPerson'] = ge_linked('tblZoomMeeting', ['createdByID' => D], ['accountID' => ge_id($r['zoomOfPerson'])]);
    $r['zoomOfC']        = ge_linked('tblZoomAccount', ['userID' => C]);
    $r['meetingViaC']    = ge_linked('tblZoomMeeting', ['createdByID' => $p], ['accountID' => ge_id($r['zoomOfC'])]);

    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

    $before = [];
    foreach ($r as $name => $ref) {
        $before[$name] = ge_row($ref);
    }

    // Everything NOT named here must come through the erasure byte for byte:
    // the whole-database comparison in section 4 holds it to that.
    $mayChange = ['inviteAccepted', 'inviteSent', 'swapAsked', 'swapAskedDone', 'booking', 'bookingApproved',
        'loanBorrowed', 'loanApproved', 'loanOutside',
        'registration', 'registrationTyped', 'registrationOwn',
        'visitor', 'noteByPerson', 'visitorIsC', 'visitorIsP', 'noteAboutP', 'card', 'taskGiven', 'taskMade',
        // 🧾 'visitByPerson' LEFT this list with #703 (D-016): a visit the
        //    person MADE now comes through the erasure byte for byte, number
        //    and name, and section 4 holds it to that. 'dbsByPerson' was never
        //    on it, for the same reason.
        //    'checkin' LEFT it too with #703 round 2 (D-111): a check-in the
        //    person checked out now comes through byte for byte as well.
        'slotOfPerson', 'slotOfC', 'swapWaiting', 'swapAccepted', 'visitFollowUp', 'payment',
        'pledge', 'giftToPledge', 'zoomOfPerson', 'meetingViaPerson', 'meetingViaC'];

    return ['refs' => $r, 'before' => $before, 'mayChange' => $mayChange];
}

/**
 * 🔢 Give EVERY person column in the database the person's number.
 *
 * ge_buildWorld() makes a row for each column an instruction matches on. This
 * makes one for every OTHER column that can hold an account number - in every
 * table, whether the written list knows the table or not - so that section 4c
 * can say which of them an erasure leaves behind.
 *
 * Left out, and checked by name elsewhere: the account row itself, and the
 * erasure request (a made-up one would be closed along with the real one).
 *
 * @return array{rows: array<int, array{where: string, ref: array}>, untried: string[]}
 */
function ge_buildEveryPersonColumn(int $person, array $instructions): array
{
    global $mysqli;
    $matched = [];
    foreach ($instructions as $instruction) {
        $matched[(string) $instruction['table'] . '.' . (string) $instruction['userCol']] = true;
    }

    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
    $rows    = [];
    $untried = [];
    foreach (ge_q("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME") as $one) {
        $table = (string) $one['t'];
        if (in_array($table, ['tblUsers', 'tblErasureRequest', 'tblErasureAudit'], true) === true) {
            continue;
        }
        foreach (ge_personColumns($table) as $column) {
            if (isset($matched[$table . '.' . $column]) === true) {
                continue;
            }
            try {
                $rows[] = ['where' => $table . '.' . $column, 'ref' => ge_insert($table, [$column => $person])];
            } catch (mysqli_sql_exception | RuntimeException $e) {
                // A unique key that will not take a second made-up row, or a
                // table with no key to find the row again by.
                $untried[] = $table . '.' . $column;
            }
        }
    }
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

    return ['rows' => $rows, 'untried' => $untried];
}

/**
 * 🧾 The lines the giving-records step should write for a person, worked out
 *    from the rows in the database BEFORE a run, not from the eraser.
 *
 * One line per organisation that holds a gift, a tax declaration or a
 * statement record of theirs, in organisation order. Every made-up
 * organisation follows the default rule (only gifts with a declaration,
 * receipt or statement keep the name), so: an organisation with a
 * declaration or a statement keeps something ("retain"); one with gifts only
 * keeps nothing, and its gifts lose their donor ("anonymise"). On a SECOND
 * run the gift-only organisations are no longer found at all, because their
 * gifts have no donor left, and the others say "already dealt with", which
 * is "retain" too.
 *
 * @return array<int, array{0: string, 1: string[], 2?: string}>
 */
function ge_expectedGivingLines(int $person): array
{
    $sites = [];
    foreach (['tblGivingEntry' => 'gifts', 'tblGiftAidDeclaration' => 'evidence', 'tblGivingStatementLog' => 'evidence'] as $table => $kind) {
        foreach (ge_q('SELECT siteID, COUNT(*) AS n FROM `' . $table . '` WHERE donorID = ? GROUP BY siteID', 'i', [$person]) as $row) {
            $sites[(int) $row['siteID']][$kind] = ($sites[(int) $row['siteID']][$kind] ?? 0) + (int) $row['n'];
        }
    }
    // An organisation where the person is named only on a counted envelope
    // is looked at too (added after the independent check of 12 October
    // 2026): the gift made from an envelope in an open count may be one that
    // keeps the donor's name. With nothing else there, nothing is kept.
    foreach (ge_q('SELECT cs.siteID, COUNT(*) AS n FROM tblCountEnvelopes ce INNER JOIN tblCountSessions cs ON cs.countSessionID = ce.countSessionID '
        . 'WHERE ce.giverID = ? GROUP BY cs.siteID', 'i', [$person]) as $row) {
        $sites[(int) $row['siteID']]['envelopes'] = (int) $row['n'];
    }
    ksort($sites);
    $lines = [];
    foreach ($sites as $siteId => $held) {
        $lines[] = ['GivingRecords', [($held['evidence'] ?? 0) > 0 ? 'retain' : 'anonymise'], 'organisation #' . $siteId];
    }
    if ($lines === []) {
        $lines[] = ['GivingRecords', ['none']];
    }
    // Then ONE line for the counted envelopes, whatever organisation each is
    // at. In the made-up world none is in an open count at an organisation
    // that keeps the giver's name, so every one loses its giver.
    $envelopes = (int) ge_one('SELECT COUNT(*) AS n FROM tblCountEnvelopes WHERE giverID = ?', 'i', [$person])['n'];
    $lines[]   = $envelopes > 0 ? ['CountEnvelopes', ['anonymise'], $envelopes . ' rows'] : ['CountEnvelopes', ['none']];

    return $lines;
}

/** Run the real erasure. Returns its answer, or the exception it threw. */
function ge_execute(int $requestId, int $person, int $admin = ADMIN): mixed
{
    try {
        return GdprEraser::execute($requestId, $person, $admin);
    } catch (Throwable $e) {
        return $e;
    }
}

/**
 * Look at every made-up row after a run and say what is wrong with it.
 *
 * @param string[] $expectStillNamed "table.column" of instructions that were
 *                                   made to fail, whose rows must be untouched.
 *
 * @return array{problems: string[], left: string[], r2: int, checked: int}
 */
function ge_checkRows(array $world, array $before, array $expectStillNamed = []): array
{
    $person   = $world['person'];
    $problems = [];
    $left     = [];
    $r2       = 0;
    $checked  = 0;

    foreach ($world['rows'] as $n => $tracked) {
        $instruction = $world['instructions'][$tracked['i']];
        $table       = (string) $instruction['table'];
        $col         = (string) $instruction['userCol'];
        $action      = (string) $instruction['action'];
        $was         = $before[$n];
        $now         = ge_row($tracked['ref']);
        $label       = $table . ($col === '' ? '' : '.' . $col) . ' (' . $action . ', ' . $tracked['kind'] . ')';
        $checked++;
        if ($tracked['kind'] === 'R2') {
            $r2++;
        }
        if ($table === 'tblUsers') {
            continue; // checked by name in section 1
        }

        if (in_array($table . '.' . $col, $expectStillNamed, true) === true) {
            if ($now !== $was) {
                $problems[] = $label . ': its step failed, yet the row changed';
            }
            continue;
        }

        if ($action === 'delete') {
            if ($now !== null) {
                $problems[] = $label . ': the row is still there';
            }
            continue;
        }
        if ($now === null) {
            $problems[] = $label . ': the row was DELETED and should have been kept';
            continue;
        }

        $onUpdate = [];
        // 🧮 AND THE COLUMNS THE DATABASE WORKS OUT FOR ITSELF. A generated
        //    column is a FUNCTION of the stored ones, so it necessarily changes
        //    whenever an erasure empties one of its inputs — comparing it is
        //    comparing the same fact twice and calling the second one a fault.
        //
        //    `ge_insert()` already steps over these when it builds a row (the
        //    database refuses a value for them); this loop did not, which is
        //    the asymmetry that broke it.
        //
        //    WHAT MADE IT SHOW UP, because it is worth knowing this was not a
        //    real erasure gap: migration 224 (#487) added
        //    `tblEventAttendance.attendeeRef`, VIRTUAL, as
        //    `COALESCE(CONCAT('u:', userID), CONCAT('w:', walkinName))`. This
        //    test's made-up row fills BOTH `userID` and `walkinName`, so when
        //    erasure emptied `userID` the worked-out value flipped from
        //    "u:920001" to "w:<made-up name>" and four checks reported a column
        //    changing that nothing had written.
        //
        //    A REAL ROW NEVER HOLDS BOTH: `calendar/event-attendance-mark.php`
        //    inserts either `userID` or `walkinName` (checked, both statements),
        //    so after an erasure a real row's `attendeeRef` becomes EMPTY, which
        //    is exactly what #487 says it must be — two erased people cannot be
        //    told apart. So the erasure is right and the comparison was wrong.
        $worked   = [];
        foreach (ge_columns($table) as $c) {
            if (stripos((string) $c['extra'], 'on update') !== false) {
                $onUpdate[] = $c['name'];
            }
            if (stripos((string) $c['extra'], 'GENERATED') !== false) {
                $worked[] = (string) $c['name'];
            }
        }

        // Roll-out package A2b. The made-up gift is not a kept gift (no
        // declaration or statement at its organisation covers it), so the
        // giving-records step must have taken the donor's number AND any
        // typed name off it, and nothing else. Its instruction says "keep",
        // which is about KEPT gifts; section 11 checks those by name.
        // The same goes for the made-up counted envelope: its count is not one
        // at an organisation that keeps the giver's name, so it loses its
        // giver, though its instruction says "keep".
        $notKept = ['tblGivingEntry.donorID' => ['donorID', 'donorName'], 'tblCountEnvelopes.giverID' => ['giverID', 'giverName']][$table . '.' . $col] ?? null;
        if ($notKept !== null) {
            foreach ($now as $name => $value) {
                if (in_array($name, $notKept, true) === true) {
                    if ($value !== null) {
                        $problems[] = $label . ': a gift or envelope that is not kept still holds `' . $name . '`';
                    }
                } elseif (in_array($name, $onUpdate, true) === false && $value !== $was[$name]) {
                    $problems[] = $label . ': `' . $name . '` changed on a gift, from ' . json_encode($was[$name]) . ' to ' . json_encode($value);
                }
            }
            continue;
        }

        if ($action === 'retain') {
            foreach ($now as $name => $value) {
                if ($table === 'tblGivingStatementLog' && $name === 'emailedTo') {
                    if ($value !== null) {
                        $problems[] = $label . ': the mailed-to address is still there';
                    }
                    continue;
                }
                if (in_array($name, $onUpdate, true) === false && $value !== $was[$name]) {
                    $problems[] = $label . ': kept row changed in `' . $name . '`';
                }
            }
            continue;
        }

        // anonymise
        $listed  = array_map('strval', (array) ($instruction['nullCols'] ?? []));
        $setsFor = (array) ($instruction['sqlSets'] ?? []);
        // 🏠 #809: an R2 row names the person in EVERY person column at once,
        //    so EVERY instruction on this table whose column holds them really
        //    runs on it — and what each of those empties is expected here. The
        //    first such pair is a small group whose creator is also the HOST
        //    of its meeting place: the host instruction empties the address
        //    (D-122, D-124). R1 rows stay strict: on a row naming the person in
        //    ONE column, only that column's own instruction may change it, so
        //    "erasing the creator must not empty the address" is still caught.
        if (($tracked['kind'] ?? '') === 'R2') {
            foreach ($world['instructions'] as $sibling) {
                if ((string) $sibling['table'] === $table && (string) $sibling['action'] === 'anonymise'
                    && in_array((string) $sibling['userCol'], (array) ($tracked['cols'] ?? []), true) === true
                ) {
                    $listed  = array_merge($listed, array_map('strval', (array) ($sibling['nullCols'] ?? [])));
                    $setsFor = array_merge($setsFor, (array) ($sibling['sqlSets'] ?? []));
                }
            }
        }
        $people = ge_personColumns($table);
        // A column an instruction changes ON PURPOSE with a fixed piece of
        // SQL (`sqlSets`): today only the status of a swap request, which is
        // cancelled if it was waiting. This loop cannot work out what the
        // new value should be, so it steps over that column - and section 3b
        // checks the exact value by name, on a waiting request AND on an
        // accepted one. tools/gdpr-coverage-selftest.php holds the list of
        // such pieces to exactly that one.
        $changedOnPurpose = [];
        foreach ($setsFor as $piece) {
            if (preg_match('/^`(\w+)`\s*=/', (string) $piece, $m) === 1) {
                $changedOnPurpose[] = $m[1];
            }
        }
        foreach ($now as $name => $value) {
            if (in_array($name, $onUpdate, true) === true || in_array($name, $changedOnPurpose, true) === true
                || in_array($name, $worked, true) === true
            ) {
                continue;
            }
            // An R2 row names the person in several columns, each emptied
            // by its own instruction.
            $mayEmpty = $name === $col || in_array($name, $listed, true) === true
                || in_array($name, (array) ($tracked['cols'] ?? []), true) === true;
            $isPerson = in_array($name, $people, true) === true;
            if ($mayEmpty === true && ($isPerson === false || (int) $was[$name] === $person)) {
                // The person's own number, or free text about them: must go,
                // unless the database forbids emptying the column.
                if (ge_isNullable($table, $name) === true) {
                    if ($value !== null) {
                        $problems[] = $label . ': `' . $name . '` was not emptied';
                    }
                } else {
                    $left[] = $table . '.' . $name;
                    if ($value !== $was[$name]) {
                        $problems[] = $label . ': `' . $name . '` cannot be empty, yet it changed';
                    }
                }
                continue;
            }
            if ($value !== $was[$name]) {
                $problems[] = $label . ': `' . $name . '` changed from ' . json_encode($was[$name]) . ' to ' . json_encode($value)
                    . ($isPerson === true ? ' — ANOTHER PERSON\'S NUMBER' : '');
            }
            if ($isPerson === true && $value !== null && (int) $value === $person) {
                $problems[] = $label . ': `' . $name . '` still names the erased person';
            }
        }
    }

    return ['problems' => $problems, 'left' => array_values(array_unique($left)), 'r2' => $r2, 'checked' => $checked];
}

/**
 * Compare a run's audit lines with what its instructions should have written,
 * one by one and in order.
 *
 * @param array    $lines       The audit lines of ONE run, in order.
 * @param bool     $demoLine    Whether the Demo Data step wrote a line first.
 * @param string[] $failTables  Tables whose steps were made to fail.
 * @param string   $lastAction  'completed' for a clean run, 'failed' otherwise.
 *
 * `$world['givingLines']` must hold ge_expectedGivingLines() as worked out
 * just before the run being checked.
 *
 * @return string[] What is wrong; empty when the trail is exactly as expected.
 */
function ge_checkAudit(array $world, array $lines, bool $demoLine, array $failTables, string $lastAction): array
{
    $problems = [];
    $expected = [];
    if ($demoLine === true) {
        $expected[] = ['tblDemoDataRegister', ['delete']];
    }
    // Roll-out package A2b: the giving-records step, straight after the Demo
    // Data step and before the first instruction. One line per organisation.
    foreach ($world['givingLines'] as $line) {
        $expected[] = $line;
    }
    // Mail package M3 (#592): the two steps that find the person by their
    // e-mail ADDRESS, straight after the giving-records step and before the
    // first instruction. First the mail queue (the made-up person has no
    // mail waiting, so it must say that nothing was held), then the send
    // log, whose line used to come after the giving-statement lines below.
    $expected[] = ['tblMailQueue', ['none']];
    $expected[] = ['tblEmailLog', ['anonymise']];
    // #1064 round 5: the same two steps for the address the person held before
    // somebody else changed it, when they have one. Nothing was sent to it in
    // the made-up world, so both say that nothing was held.
    for ($e = 0; $e < (int) ($world['earlier'] ?? 0); $e++) {
        $expected[] = ['tblMailQueue', ['none']];
        $expected[] = ['tblEmailLog', ['none']];
    }
    // #707: the change history ABOUT the person, straight after the send log
    // and still before the first instruction — it has to run before the walk
    // deletes the membership rows it finds some of its rows through. In the
    // made-up worlds nothing has written a change history about this person,
    // so it says that nothing was held; section 20 builds a world where it
    // really has something to empty.
    // #1067: the remembered map positions of the person's own addresses come BEFORE
    // the change history (and before the merged-in accounts' details are emptied):
    // the walk empties the addresses they are found by. The made-up worlds hold no
    // such position.
    // The Mailercloud package: the person's list contact is removed from Mailercloud first (made-up world: a
    // stand-in answers "removed"; a second run finds nothing held).
    $expected[] = ['tblMailercloudMember', ['delete', 'none']];
    $expected[] = ['tblGeocodeCache', ['none']];
    // The private originals of noticeboard pictures (D-282), then the unfinished noticeboard suggestions (#1257 B4):
    // each writes one line, and the made-up world holds neither.
    $expected[] = ['NoticeboardPictureOriginals', ['none']];
    $expected[] = ['NoticeboardSuggestions', ['none']];
    $expected[] = ['tblAuditTrail', ['none']];
    $rowsFor = [];
    foreach ($world['rows'] as $tracked) {
        if ($tracked['kind'] === 'R1') {
            $rowsFor[$tracked['i']] = ($rowsFor[$tracked['i']] ?? 0) + 1;
        }
    }
    // The R2 rows (the person in several columns of one row) and the
    // hand-built linked rows of section 3b are found by instructions too.
    // Each is counted for every instruction whose column names the person on
    // it, and each line's row count has to match EXACTLY: a count that is one
    // too high would mean an instruction touched a row it should not.
    // 🧬 A parent-matched instruction's count was worked out while the world
    //    was built (#709), because the erasure empties the parent's own column
    //    and the question cannot be asked afterwards. It REPLACES the R1 count
    //    rather than adding to it: the join counted every row, R1 included.
    foreach ((array) ($world['viaRowsFor'] ?? []) as $i => $n) {
        $rowsFor[$i] = (int) $n;
    }
    foreach ($world['instructions'] as $i => $instruction) {
        foreach ($world['linkedBefore'] ?? [] as $row) {
            $column = (string) $instruction['userCol'];
            if ($row !== null && $column !== '' && $row['__table'] === $instruction['table']
                && array_key_exists($column, $row) === true && $row[$column] !== null && (int) $row[$column] === $world['person']
            ) {
                $rowsFor[$i] = ($rowsFor[$i] ?? 0) + 1;
            }
        }
    }
    foreach ($world['instructions'] as $i => $instruction) {
        $table  = (string) $instruction['table'];
        $name   = $table . '.' . (string) $instruction['userCol'];
        $action = (string) $instruction['action'];
        if (in_array($table, $failTables, true) === true) {
            $expected[] = [$table, ['failed']];
        } elseif ($action === 'anonymise' && in_array($name, KNOWN_LEFT_IN_PLACE, true) === true) {
            $expected[] = [$table, ['skip', 'partial']];
        } elseif ($name === 'tblGivingEntry.donorID' || $name === 'tblCountEnvelopes.giverID') {
            // "Kept" is about gifts (and open-count envelopes) that keep the
            // donor's name. The made-up ones do not, and have already lost
            // their donor by now, so this instruction finds nothing and must
            // say so.
            $expected[] = [$table, ['none']];
        } elseif ($table === 'tblMailercloudMember') {
            // The Mailercloud step above already removed the person's rows (after taking them out of
            // the outside list), so the walk's own instruction for this table finds nothing.
            $expected[] = [$table, ['none']];
        } elseif ($action === 'retain') {
            $expected[] = [$table, ['retain']];
        } else {
            $expected[] = [$table, [$action], (string) ($rowsFor[$i] ?? 0) . ' rows'];
        }
    }
    $expected[] = ['GivingStatementPdfFiles', ['delete']];
    $expected[] = ['tblGivingStatementLog', ['anonymise']];
    $expected[] = ['ProfileImageFiles', ['delete'], '1 file(s)'];
    $expected[] = ['tblErasureRequest', [$lastAction]];

    if (count($lines) !== count($expected)) {
        $problems[] = count($lines) . ' audit lines were written and exactly ' . count($expected) . ' were expected';
    }
    foreach ($expected as $n => $want) {
        $line = $lines[$n] ?? null;
        if ($line === null) {
            $problems[] = 'line ' . ($n + 1) . ' is missing (expected ' . $want[0] . ')';
            break;
        }
        if ($line['tableName'] !== $want[0] || in_array($line['action'], $want[1], true) === false) {
            $problems[] = 'line ' . ($n + 1) . ': expected ' . $want[0] . ' ' . implode('/', $want[1]) . ', found '
                . $line['tableName'] . ' ' . $line['action'] . ' (' . mb_substr((string) $line['details'], 0, 120) . ')';
        } elseif (isset($want[2]) === true && $line['action'] !== 'partial' && (string) $line['recordKey'] !== $want[2]) {
            $problems[] = 'line ' . ($n + 1) . ' (' . $want[0] . '): expected "' . $want[2] . '", found "' . (string) $line['recordKey'] . '"';
        }
        if (stripos((string) $line['details'], 'table-missing') !== false) {
            $problems[] = 'line ' . ($n + 1) . ' (' . $want[0] . ') says "table-missing" about a table that exists';
        }
    }

    return $problems;
}

/** The tracked row of one instruction, found by table and matched column. */
function ge_find(array $world, string $table, string $col): ?array
{
    foreach ($world['rows'] as $n => $tracked) {
        $instruction = $world['instructions'][$tracked['i']];
        if ($tracked['kind'] === 'R1' && $instruction['table'] === $table && $instruction['userCol'] === $col) {
            return ['n' => $n, 'ref' => $tracked['ref'], 'action' => (string) $instruction['action']];
        }
    }

    return null;
}

// =============================================================================
ge_section('0', 'The made-up world');
// =============================================================================
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(C, 'Cal Control', 'cal.control@selftest.invalid');
ge_user(D, 'Dee Control', 'dee.control@selftest.invalid');
ge_user(ADMIN, 'Ada Admin', 'ada.admin@selftest.invalid');
// Ada really is an administrator. Many of the people erased below are made
// administrators by their world, and an erasure of the LAST administrator is
// refused, so there has to be somebody who is not being erased.
ge_q('UPDATE `tblUsers` SET `isAdmin` = 1, `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [ADMIN]);
// C's own row in every table an instruction touches: every person column on
// it names C. And one row in each kept table that no column ties to anybody.
$controlTables = [];
foreach (GdprEraser::catalogue() as $instruction) {
    $controlTables[(string) $instruction['table']] = true;
}
unset($controlTables['tblUsers']);
foreach (array_keys($controlTables) as $table) {
    ge_insert($table, [], [], C);
}
ge_insert('tblDemoDataRegister', [], ['tableName' => 'tblUsers', 'rowID' => C]);
ge_insert('tblEmailLog', [], ['toRecipients' => 'cal.control@selftest.invalid']);
$controlFile = $statementDir . DIRECTORY_SEPARATOR . 'statement-' . C . '-2025.pdf';
file_put_contents($controlFile, 'made-up statement');
$GLOBALS['ge_files'][] = $controlFile;
// 🧹 #721's control: a PART-WRITTEN statement belonging to the control person.
//    Without it the widened glob (`*.pdf*`) could be widened further still —
//    to every donor's part file, or to a pattern with no donor number in it —
//    and the only check would be the one saying the erased person's file went.
//    An erasure must take one person's file and leave the other's.
$controlPartFile = $statementDir . DIRECTORY_SEPARATOR . 'statement-' . C . '-2024.pdf'
    . Pdf::PART_MARK . 'ffeeddccbbaa';
file_put_contents($controlPartFile, 'half a made-up statement');
$GLOBALS['ge_files'][] = $controlPartFile;
$GLOBALS['ge_partStatement'][C] = $controlPartFile;
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

$worldA = ge_buildWorld(P_A, 'pat.erased@selftest.invalid', 'Pat Erased');
ge_mailercloudStandIn();
ge_request(REQ_A, P_A, 'pat.erased@selftest.invalid', 'Pat Erased', 'processing', 'Pat rang the office about this.');
ge_request(REQ_A_DUP, P_A, 'pat.erased@selftest.invalid', 'Pat Erased', 'pending_review');
ge_request(REQ_A_OLD, P_A, 'pat.old-address@selftest.invalid', 'Pat Erased', 'cancelled', 'Pat changed their mind.');
ge_request(REQ_C, C, 'cal.control@selftest.invalid', 'Cal Control', 'pending_review', 'Cal\'s own request.');
// Roll-out package A2a: three more requests around the same account.
//  - one of P_A's own left at "processing" by a run that died;
//  - one P_A filed at a SECOND organisation, still waiting there;
//  - D's request, finished long ago, which P_A carried out as administrator.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_2]);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_A_STUCK, P_A, 'pat.erased@selftest.invalid', 'Pat Erased', 'processing');
ge_request(REQ_A_SITE2, P_A, 'pat.erased@selftest.invalid', 'Pat Erased', 'pending_review');
ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [SITE_2, REQ_A_SITE2]);
ge_request(REQ_D_DONE, null, 'deleted-' . REQ_D_DONE . '@example.invalid', '', 'completed');
ge_q('UPDATE tblErasureRequest SET subjectName = NULL, processedAt = NOW(), processedByID = ? WHERE requestID = ?', 'ii', [P_A, REQ_D_DONE]);
foreach ([REQ_A, REQ_A_DUP, REQ_A_OLD, REQ_A_STUCK, REQ_A_SITE2, REQ_D_DONE] as $requestId) {
    $worldA['allowed'][ge_keyText('tblErasureRequest', ['requestID' => $requestId])] = true;
}
$requestDoneWas = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_D_DONE]);

// 🤝 The linked rows of section 3b.
$linkedA = ge_buildLinked(P_A);
// Each linked row as it was, with its table's name beside it, so the audit
// check can work out how many rows every instruction should report.
foreach ($linkedA['before'] as $name => $row) {
    $worldA['linkedBefore'][$name] = $row === null ? null : array_merge($row, ['__table' => $linkedA['refs'][$name]['table']]);
}
foreach ($linkedA['mayChange'] as $name) {
    $worldA['allowed'][ge_keyText($linkedA['refs'][$name]['table'], $linkedA['refs'][$name]['key'])] = true;
}

// 🖼️ Photos. P_A's own file is made by ge_buildWorld(). Here: C's own photo,
//    which must not be touched, and a file that P_A's account AND D's both
//    point at, which must be kept because it is D's photo too.
$controlPhoto = ge_file('_uploads/directory/' . C . '.jpg');
ge_q('UPDATE tblUsers SET displayPhoto = ? WHERE userID = ?', 'si', ['directory/' . C . '.jpg', C]);
$sharedPhoto = ge_file('_uploads/directory/shared-with-dee.png');
ge_q("UPDATE tblUsers SET avatarPath = 'directory/shared-with-dee.png' WHERE userID = ?", 'i', [P_A]);
ge_q("UPDATE tblUsers SET displayPhoto = 'directory/shared-with-dee.png' WHERE userID = ?", 'i', [D]);

// 📧 The send log, for section 5c: P_A's address beside a LONGER address that
//    contains it; that longer address on its own (must not be touched); and
//    P_A's address written with capitals and no space after the comma.
$logBesideLonger = ge_insert('tblEmailLog', [], ['toRecipients' => 'xpat.erased@selftest.invalid, pat.erased@selftest.invalid']);
$logOnlyLonger   = ge_insert('tblEmailLog', [], ['toRecipients' => 'xpat.erased@selftest.invalid']);
$logCapitals     = ge_insert('tblEmailLog', [], ['toRecipients' => 'Pat.Erased@SELFTEST.invalid,dee.control@selftest.invalid']);
$worldA['allowed'][ge_keyText('tblEmailLog', $logBesideLonger['key'])] = true;
$worldA['allowed'][ge_keyText('tblEmailLog', $logCapitals['key'])]     = true;

// 🔢 The person's number in every OTHER person column of every table (4c).
$everyColumnA = ge_buildEveryPersonColumn(P_A, $worldA['instructions']);

// 📝 A step of an approval route given to the person by name: the one place
//    an account number is kept as TEXT (see TEXT_THAT_CAN_HOLD_AN_ACCOUNT_NUMBER).
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$stepForPerson = ge_insert('tblWorkflowSteps', [], ['assigneeType' => 'user', 'assigneeValue' => (string) P_A]);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

// 🧾 What the giving-records step should write for this person, worked out
//    from the rows as they are now.
$worldA['givingLines'] = ge_expectedGivingLines(P_A);
$givingCountA          = count($worldA['givingLines']);

$instructionCount = count($worldA['instructions']);
$tablesCovered    = count($controlTables) + 1;
echo '   ' . $instructionCount . ' instructions over ' . $tablesCovered . ' tables; ' . count($worldA['rows'])
    . " made-up rows for the person; one control row per table.\n";
ge_ok('the world was built: a row for every instruction (more than 130 of them)',
    $instructionCount > 130 && count($worldA['rows']) >= $instructionCount,
    $instructionCount . ' instructions, ' . count($worldA['rows']) . ' rows');

$beforeRowsA = [];
foreach ($worldA['rows'] as $n => $tracked) {
    $beforeRowsA[$n] = ge_row($tracked['ref']);
}
$missingBefore = array_keys(array_filter($beforeRowsA, static fn ($row): bool => $row === null));
ge_ok('every made-up row can be read back before the run', $missingBefore === [], json_encode($missingBefore));
$printsBeforeA = ge_snapshot();
echo '   ' . count($printsBeforeA) . " rows fingerprinted across the whole database.\n";

// "What we hold about you" (/account/my-data) must list the person's own
// erasure requests and the state each is in. It briefly stopped doing so: the
// list is built from the same instructions as the erasure, and #510 took the
// request out of those.
$ownRequest = static function (int $person): ?array {
    foreach (GdprEraser::inventory($person) as $held) {
        if ($held['table'] === 'tblErasureRequest') {
            return $held;
        }
    }

    return null;
};
$heldA = $ownRequest(P_A);
$heldC = $ownRequest(C);
// #927: what "what we hold about you" says, BEFORE the run, about whether each
// anonymised kind of record keeps the account number. Section 4c holds it to
// what the run really leaves.
$inventoryBeforeA = GdprEraser::inventory(P_A);
ge_ok('"what we hold about you" lists the person\'s own erasure requests, with the state of each',
    $heldA !== null && $heldA['rows'] === 5 && $heldA['action'] === 'anonymise'
    && str_contains($heldA['reason'], '2 processing') && str_contains($heldA['reason'], '2 pending review')
    && str_contains($heldA['reason'], '1 cancelled')
    && $heldC !== null && $heldC['rows'] === 1 && str_contains($heldC['reason'], '1 pending review'),
    json_encode([$heldA, $heldC]));

// =============================================================================
ge_section('1', 'A run ends, the request survives, and it is closed (#510)');
// =============================================================================
$resultA = ge_execute(REQ_A, P_A);
ge_ok('the run ends without an exception',
    ($resultA instanceof Throwable) === false,
    $resultA instanceof Throwable ? get_class($resultA) . ': ' . $resultA->getMessage() : '');
if ($resultA instanceof Throwable || is_array($resultA) === false) {
    // Nothing below can be trusted after a crash, and running on would bury
    // the one line that matters under a hundred that follow from it.
    echo "\nThe erasure did not finish, so the remaining sections were not run.\n";
    ge_finish();
}
ge_ok('it reports no failed step, and the number of steps it ran',
    // CHANGED by roll-out package A2b: + 5 became + 6 (the giving-records step).
    // CHANGED by mail package M3: + 6 became + 7 (the mail queue's step).
    // CHANGED by #707: + 7 became + 8 (the change-history step).
    // CHANGED by #1064 round 5: + 2 more when the person has an earlier address
    // (the mail queue and send log searched by it too).
    $resultA['failed'] === 0 && $resultA['changed'] === true
        && $resultA['steps'] === $instructionCount + 12 + 2 * $worldA['earlier'],
    json_encode($resultA) . ' (expected steps: ' . ($instructionCount + 12 + 2 * $worldA['earlier']) . ')');

$reqA = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_A]);
ge_ok('the request row still exists and is "completed"', $reqA !== null && $reqA['status'] === 'completed', json_encode($reqA));
ge_ok('its account number, name, notes and token are cleared, and its address replaced',
    $reqA !== null && $reqA['userID'] === null && $reqA['subjectName'] === null && $reqA['notes'] === null
    && $reqA['confirmToken'] === null && $reqA['subjectEmail'] === 'deleted-' . REQ_A . '@example.invalid',
    json_encode($reqA));
ge_ok('its dates and who processed it are kept (the record that it was done)',
    $reqA !== null && $reqA['processedAt'] !== null && (int) $reqA['processedByID'] === ADMIN
    && $reqA['requestedAt'] !== null && $reqA['dueBy'] !== null, json_encode($reqA));

$reqDup = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_A_DUP]);
ge_ok('a second waiting request from the same account is closed with it and cleared',
    $reqDup !== null && $reqDup['status'] === 'completed' && $reqDup['userID'] === null && $reqDup['subjectName'] === null
    && $reqDup['subjectEmail'] === 'deleted-' . REQ_A_DUP . '@example.invalid',
    json_encode($reqDup));
$dupAudit = ge_audit(REQ_A_DUP);
ge_ok('...with one line in its own audit trail naming the request that did the work',
    count($dupAudit) === 1 && $dupAudit[0]['action'] === 'completed' && str_contains((string) $dupAudit[0]['details'], '#' . REQ_A)
    && GdprEraser::verifyAuditChain(REQ_A_DUP) === true, json_encode($dupAudit));
// Roll-out package A2a. One left at "processing" by a run that died used to
// have its account number cleared and then stay at "processing" for ever.
$reqStuck   = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_A_STUCK]);
$stuckAudit = ge_audit(REQ_A_STUCK);
ge_ok('another request from the same account that was stuck at "processing" is closed with it too, with one line saying why',
    $reqStuck !== null && $reqStuck['status'] === 'completed' && $reqStuck['userID'] === null
    && $reqStuck['subjectEmail'] === 'deleted-' . REQ_A_STUCK . '@example.invalid'
    && count($stuckAudit) === 1 && $stuckAudit[0]['action'] === 'completed' && str_contains((string) $stuckAudit[0]['details'], '#' . REQ_A),
    json_encode([$reqStuck, $stuckAudit]));
// A request at ANOTHER organisation is closed too. Its administrator cannot
// open this organisation's report, so the line must not send them to it, nor
// hand them this organisation's request number.
$reqSite2   = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_A_SITE2]);
$site2Audit = ge_audit(REQ_A_SITE2);
$site2Line  = (string) ($site2Audit[0]['details'] ?? '');
ge_ok('a waiting request at ANOTHER organisation is closed too, and its line does not send that organisation to a report it cannot open',
    $reqSite2 !== null && $reqSite2['status'] === 'completed' && $reqSite2['userID'] === null && (int) $reqSite2['siteID'] === SITE_2
    && count($site2Audit) === 1 && str_contains($site2Line, 'another organisation')
    && str_contains($site2Line, 'nothing more needs doing here')
    && str_contains($site2Line, 'that request') === false && str_contains($site2Line, '#' . REQ_A) === false
    && GdprEraser::verifyAuditChain(REQ_A_SITE2) === true,
    json_encode([$reqSite2, $site2Audit]));
// D's finished request, which the erased person carried out as administrator.
$requestDoneNow = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_D_DONE]);
$closingLine    = ge_audit(REQ_A);
$closingLine    = (string) ($closingLine[count($closingLine) - 1]['details'] ?? '');
ge_ok('on somebody else\'s request that the erased person handled as administrator, only who handled it is cleared, and the closing line says so',
    (int) $requestDoneWas['processedByID'] === P_A && $requestDoneNow !== null && $requestDoneNow['processedByID'] === null
    && ge_same($requestDoneWas, $requestDoneNow, ['processedByID']) === true && count(ge_audit(REQ_D_DONE)) === 0
    && str_contains($closingLine, 'On 1 other request(s) that this person handled as an administrator'),
    json_encode([$requestDoneNow, $closingLine]));
$reqOld = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_A_OLD]);
ge_ok('an older, cancelled request from the same account is cleared and stays "cancelled"',
    $reqOld !== null && $reqOld['status'] === 'cancelled' && $reqOld['userID'] === null && $reqOld['notes'] === null
    && $reqOld['subjectEmail'] === 'deleted-' . REQ_A_OLD . '@example.invalid', json_encode($reqOld));
$reqC = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_C]);
ge_ok('ANOTHER person\'s waiting request is untouched',
    $reqC !== null && $reqC['status'] === 'pending_review' && (int) $reqC['userID'] === C
    && $reqC['subjectEmail'] === 'cal.control@selftest.invalid' && $reqC['notes'] === 'Cal\'s own request.', json_encode($reqC));

ge_ok('after the erasure nothing links a request to the erased account, and the OTHER person still sees their own request',
    $ownRequest(P_A) === null && ($ownRequest(C)['rows'] ?? 0) === 1, json_encode([$ownRequest(P_A), $ownRequest(C)]));

$userA = ge_one('SELECT * FROM tblUsers WHERE userID = ?', 'i', [P_A]);
ge_ok('the account row is emptied, never deleted',
    $userA !== null && $userA['fullName'] === GdprEraser::TOMBSTONE_NAME
    && $userA['emailAddress'] === 'deleted-' . REQ_A . '@example.invalid' && $userA['phoneNumber'] === null
    && $userA['displayAddress'] === null && $userA['latitude'] === null && $userA['totpSecret'] === null
    && (int) $userA['isActive'] === 0, json_encode($userA));
// Roll-out package A2a. All of these were left on the "emptied" account.
$userAWas = $beforeRowsA[ge_find($worldA, 'tblUsers', 'userID')['n']];

// THE WHOLE ROW, against an exact list (see ACCOUNT_AFTER_ERASURE for why).
$accountProblems = [];
$sorted          = array_merge(array_keys(ACCOUNT_AFTER_ERASURE), ACCOUNT_COLUMNS_LEFT_AS_THEY_WERE);
foreach (array_diff(array_keys((array) $userA), $sorted) as $column) {
    $accountProblems[] = '`' . $column . '` is on neither list: decide whether an erasure must empty it';
}
foreach (array_diff($sorted, array_keys((array) $userA)) as $column) {
    $accountProblems[] = '`' . $column . '` is on a list and is not a column of tblUsers';
}
foreach (ACCOUNT_AFTER_ERASURE as $column => $expected) {
    $expected = $expected === '@request' ? 'deleted-' . REQ_A . '@example.invalid' : $expected;
    $actual   = $userA[$column] ?? null;
    if ($actual !== $expected) {
        $accountProblems[] = '`' . $column . '` holds ' . json_encode($actual) . ', expected ' . json_encode($expected);
    }
    if (($userAWas[$column] ?? null) === $expected) {
        $accountProblems[] = '`' . $column . '` already held ' . json_encode($expected) . ' before the run, so nothing was proven';
    }
}
foreach (ACCOUNT_COLUMNS_LEFT_AS_THEY_WERE as $column) {
    if (($userA[$column] ?? null) !== ($userAWas[$column] ?? null)) {
        $accountProblems[] = '`' . $column . '` changed from ' . json_encode($userAWas[$column] ?? null) . ' to ' . json_encode($userA[$column] ?? null);
    }
}
ge_ok('the emptied account matches an EXACT list, column by column: ' . count(ACCOUNT_AFTER_ERASURE) . ' columns hold exactly what they should, '
    . count(ACCOUNT_COLUMNS_LEFT_AS_THEY_WERE) . ' are as they were, and no column of the account is on neither list',
    $accountProblems === [], implode('; ', $accountProblems));
ge_ok('the biography the person wrote is cleared, and so are the links to their photo',
    $userAWas['displayBio'] !== null && $userAWas['displayPhoto'] !== null && $userAWas['avatarPath'] !== null
    && $userA['displayBio'] === null && $userA['displayPhoto'] === null && $userA['avatarPath'] === null, json_encode($userA));
ge_ok('an emptied account is no longer an administrator, and its two-step sign-in is switched off',
    (int) $userAWas['isAdmin'] === 1 && (int) $userAWas['isRootAdmin'] === 1 && (int) $userAWas['totpEnabled'] === 1
    && (int) $userA['isAdmin'] === 0 && (int) $userA['isRootAdmin'] === 0 && (int) $userA['totpEnabled'] === 0, json_encode($userA));
// The key inside the person's private calendar-feed address. The feed looks
// an account up by it without asking whether the account is still active, so
// while it stayed on the emptied account that address went on answering.
ge_ok('the key to the person\'s private calendar feed is cleared, so the feed address stops working; so are their notification choices',
    $userAWas['calendarToken'] !== null && $userAWas['notifyPrefs'] !== null
    && $userA['calendarToken'] === null && $userA['notifyPrefs'] === null
    && ge_one('SELECT userID FROM tblUsers WHERE calendarToken = ?', 's', [(string) $userAWas['calendarToken']]) === null,
    json_encode([$userA['calendarToken'], $userA['notifyPrefs']]));
$photoLine = array_values(array_filter(ge_audit(REQ_A), static fn (array $l): bool => $l['tableName'] === 'ProfileImageFiles'));
ge_ok('the photo FILE is deleted; another person\'s photo is still there; a file another account also uses is kept, and the line says so',
    is_file($worldA['photo']) === false && is_file($controlPhoto) === true && is_file($sharedPhoto) === true
    && count($photoLine) === 1 && $photoLine[0]['action'] === 'delete' && $photoLine[0]['recordKey'] === '1 file(s)'
    && str_contains((string) $photoLine[0]['details'], '1 file(s) kept because another account uses the same one')
    && str_contains((string) $photoLine[0]['details'], (string) P_A) === false,
    json_encode([is_file($worldA['photo']), is_file($controlPhoto), is_file($sharedPhoto), $photoLine]));

// =============================================================================
ge_section('2', 'The audit trail: one line per instruction, in order, and sealed');
// =============================================================================
$auditA = ge_audit(REQ_A);
$auditProblems = ge_checkAudit($worldA, $auditA, true, [], 'completed');
ge_ok('exactly one line per instruction, each for the right table, with the right outcome and row count ('
    . count($auditA) . ' lines)', $auditProblems === [], implode('; ', array_slice($auditProblems, 0, 8)));
// CHANGED by roll-out package A2b: the giving-records step writes one line
// per organisation that holds giving records of the person's.
ge_ok('the number of lines is the instructions, the Demo Data step, the giving-records lines (' . $givingCountA
    // CHANGED by mail package M3: four dedicated lines became five (the mail queue's).
    // CHANGED by #707: five became six (the change history about the person).
    // CHANGED by the Mailercloud package: six became seven (the list contact removed from Mailercloud).
    // CHANGED by #1257 B4: seven became eight (the noticeboard suggestions step) — the eight is the dedicated lines; the closing line and the Demo Data step are the +11's other parts.
    . ', one per organisation), the eight dedicated lines and the closing line',
    // CHANGED by #1064 round 5: + 2 when the person has an earlier address.
    count($auditA) === $instructionCount + 12 + 2 * $worldA['earlier'] + $givingCountA && $givingCountA >= 3,
    count($auditA) . ' lines for ' . $instructionCount . ' instructions and ' . $givingCountA . ' organisations');
ge_ok('the chain of the audit trail verifies', GdprEraser::verifyAuditChain(REQ_A) === true);
// CHANGED by roll-out package A2b, in two ways. The giving-records step
// writes "retain" lines of its own, under the label GivingRecords, which are
// not table instructions and are counted in the check above. And the gift
// table's "keep" instruction finds nothing here, because the made-up gift is
// not a kept gift and has already lost its donor: its line is "nothing held"
// (ge_checkAudit() expects exactly that, by name).
$keptLines = array_values(array_filter($auditA, static fn (array $l): bool => $l['action'] === 'retain' && str_starts_with((string) $l['tableName'], 'tbl') === true));
$keptCount = count(array_filter($worldA['instructions'], static fn (array $e): bool => $e['action'] === 'retain'));
ge_ok('every kept table has a "retain" line, and none says a table is missing (' . $keptCount . ' kept tables, less the gift table and the envelope table, whose made-up rows are not kept ones)',
    $keptCount >= 10 && count($keptLines) === $keptCount - 2, count($keptLines) . ' retain lines for ' . $keptCount . ' kept tables');
$notSearched = array_values(array_filter($keptLines, static fn (array $l): bool => str_contains((string) $l['details'], 'not searched')));
$noColumn    = count(array_filter($worldA['instructions'], static fn (array $e): bool => $e['action'] === 'retain' && $e['userCol'] === ''));
ge_ok('a kept table that no column ties to an account says so, rather than claiming to have looked',
    $noColumn >= 5 && count($notSearched) === $noColumn, count($notSearched) . ' of ' . $noColumn);
// ...and that statement has to be TRUE. It goes into a sealed record. It was
// made about pastoral visits, which carry the account number of whoever made
// the visit; the written list simply had not named the column. So the claim is
// checked against the database itself: its own links to accounts, and every
// column name on GdprEraser's list.
$falselyUnlinked = [];
foreach ($worldA['instructions'] as $instruction) {
    if ($instruction['action'] === 'retain' && $instruction['userCol'] === '' && ge_personColumns((string) $instruction['table']) !== []) {
        $falselyUnlinked[] = $instruction['table'] . ' (has ' . implode(', ', ge_personColumns((string) $instruction['table'])) . ')';
    }
}
ge_ok('every table the audit trail says "no column ties to an account" really has no such column in the database',
    $falselyUnlinked === [], implode('; ', $falselyUnlinked));
// CHANGED by roll-out package A2a. This used to expect ONE "retain" line
// saying the number stays because the column cannot be empty. Migration 208
// made it emptiable, so there are now two lines, one per person column, each
// saying the visit is kept and who is detached.
$visitLine = array_values(array_filter($auditA, static fn (array $l): bool => $l['tableName'] === 'tblCareVisit'));
// CHANGED by #709 (2 November 2026): there are now THREE lines, not two. The
// first is the one that empties the NOTE, found through the case; the other two
// are the ones that detach the two workers, unchanged. The order is part of it -
// the note's line must come FIRST, because the step that empties the case's own
// `personUserID` runs between the first line and the last two, and after it the
// look-up through the case can find nothing (see whyParentLookUpUnsafe()).
//
// The `not searched` clause is kept: before migration 208 this table's line
// said "no column ties a row of this table to an account", which was untrue.
// CHANGED by #703 (the owner's decision D-016, 3 November 2026): the middle
// line is now a KEEP. Who made the visit is no longer detached; the line says
// it is kept on purpose and why, in the words a worker reads on "Request data
// erasure". It used to require 'who made the visit is detached'.
ge_ok('tblCareVisit: THREE audit lines, in order - the note emptied through the case, then who made the visit KEPT on purpose (#703), then who its follow-up was given to detached',
    count($visitLine) === 3
    && $visitLine[0]['action'] === 'anonymise' && $visitLine[1]['action'] === 'retain' && $visitLine[2]['action'] === 'anonymise'
    && str_starts_with((string) $visitLine[0]['details'], 'matched through `tblCareCase`.`personUserID`.')
    && str_contains((string) $visitLine[0]['details'], 'the note on a pastoral visit describes the person the case is about')
    && str_contains((string) $visitLine[0]['details'], 'a visit on somebody else\'s case is untouched')
    && str_starts_with((string) $visitLine[1]['details'], 'kept on purpose: pastoral visits you made keep your name and your account number as the person who made them')
    && str_contains((string) $visitLine[1]['details'], 'D-016')
    && str_contains((string) $visitLine[2]['details'], 'who its follow-up was given to is detached')
    && str_contains((string) $visitLine[0]['details'], 'not searched') === false, json_encode($visitLine));

// 🗣️ #703 round 3 (D-113): what the erasure REPORT says, read out of the sealed
//    trail. Every kept-worker line carries its WHOLE reason - nothing cuts it,
//    so the D-113 sentence at its end really reaches the report - and the line
//    every expense claim gets, because its account column cannot be emptied,
//    no longer says the row "no longer names anybody".
$keptWhole = [];
foreach (['tblCareVisit' => 'visitedByID', 'tblDbsChecks' => 'recordedByID', 'tblCareCase' => 'openedByID',
          'tblKidCheckins' => 'checkedInByID'] as $keptTable => $keptCol) {
    $reasonNow = '';
    foreach (GdprEraser::catalogue() as $instr) {
        if ($instr['table'] === $keptTable && $instr['userCol'] === $keptCol) {
            $reasonNow = (string) $instr['reason'];
        }
    }
    $lines = array_values(array_filter($auditA, static fn (array $l): bool => $l['tableName'] === $keptTable && $l['action'] === 'retain'
        && (string) $l['details'] === 'kept on purpose: ' . $reasonNow));
    if ($reasonNow === '' || count($lines) !== 1 || str_ends_with($reasonNow, '(D-113)') === false) {
        $keptWhole[] = $keptTable . '.' . $keptCol;
    }
}
$claimLine = array_values(array_filter($auditA, static fn (array $l): bool => $l['tableName'] === 'tblExpenseClaims'));
ge_ok('THE REPORT says D-113\'s truth: each kept worker line carries its whole reason, ending "(D-113)", and the expense claim\'s line says its number can still be matched back to the person rather than that it "no longer names anybody" (#703)',
    $keptWhole === [] && count($claimLine) === 1 && $claimLine[0]['action'] === 'skip'
    && str_contains((string) $claimLine[0]['details'], 'can still be matched back to the person through any record that keeps their name beside it (D-113). See migration 192.')
    && str_contains((string) $claimLine[0]['details'], 'no longer names anybody') === false,
    json_encode(['not whole' => $keptWhole, 'claim' => $claimLine]));

// =============================================================================
ge_section('3', 'Every instruction did what it says, and only that');
// =============================================================================
$rowsA = ge_checkRows($worldA, $beforeRowsA);
ge_ok('every made-up row was looked at (' . $rowsA['checked'] . ' rows)', $rowsA['checked'] === count($worldA['rows']) && $rowsA['checked'] >= $instructionCount);
ge_ok('delete: no row of the person is left. unlink: the row stays and their own number is gone. keep: the row is unchanged. '
    . 'And no OTHER person\'s number on any of those rows changed',
    $rowsA['problems'] === [], implode('; ', array_slice($rowsA['problems'], 0, 8)));
$stillThere = [];
foreach (MUST_BE_EMPTIED as $where => $columns) {
    [$table, $col] = explode('.', $where);
    $found = ge_find($worldA, $table, $col);
    $now   = $found === null ? null : ge_row($found['ref']);
    foreach ($columns as $column) {
        if ($found === null || $now === null) {
            $stillThere[] = $where . ': no row to look at';
        } elseif ($beforeRowsA[$found['n']][$column] === null) {
            $stillThere[] = $where . ': `' . $column . '` was empty before the run, so nothing was proven';
        } elseif ($now[$column] !== null) {
            $stillThere[] = $where . ': `' . $column . '` still holds ' . json_encode($now[$column]);
        }
    }
}
ge_ok('typed details about the person are emptied, by name: a prayer request\'s name, e-mail address, sender address, subject, body and partner note, a pastoral case\'s name and summary (#715), a room booking\'s stated reason and decline note (#723), an asset loan\'s contact details (#492 part 2), and the scrambled network address and browser on the person\'s own asset changes and label scans (#938, #1065)',
    $stillThere === [], implode('; ', $stillThere));
$twoColumnTables = [];
foreach ($worldA['rows'] as $tracked) {
    if ($tracked['kind'] === 'R2') {
        $twoColumnTables[] = $tracked['ref']['table'];
    }
}
// CHANGED on 11 October 2026 (#492): "at least 3" became "at least 15", now
// that every table with two or more "empty it" instructions gets such a row.
ge_ok('rows naming the person in TWO OR MORE columns were tested too, each column emptied by its own instruction (' . count($twoColumnTables)
    . ' tables: ' . implode(', ', $twoColumnTables) . ')',
    $rowsA['r2'] >= 15 && $rowsA['r2'] === count($twoColumnTables), 'only ' . $rowsA['r2']);
sort($rowsA['left']);
ge_ok('the columns that could not be emptied are exactly the known list: ' . implode(', ', KNOWN_LEFT_IN_PLACE),
    $rowsA['left'] === KNOWN_LEFT_IN_PLACE, json_encode($rowsA['left']));
$leftLines = array_values(array_filter($auditA, static fn (array $l): bool => in_array($l['action'], ['skip', 'partial'], true)));
ge_ok('...and each has an audit line saying why (' . count($leftLines) . ' line)',
    count($leftLines) === count(KNOWN_LEFT_IN_PLACE) && str_contains((string) ($leftLines[0]['details'] ?? ''), 'does not allow'),
    json_encode($leftLines));

// =============================================================================
ge_section('3b', 'Other people\'s records survive, with rows that really are linked (roll-out package A2a)');
// =============================================================================
// Until 11 October 2026 the first eight checks here would each have found the
// row DELETED: an erasure deleted every visitor, salvation card, task and rota
// slot that had been given to the person, and every swap request sent to them.
$was = $linkedA['before'];
$now = [];
foreach ($linkedA['refs'] as $name => $ref) {
    $now[$name] = ge_row($ref);
}
$linkedBuilt = array_keys(array_filter($was, static fn ($row): bool => $row === null));
ge_ok('the linked rows were all built, and each named the person where it should before the run (' . count($was) . ' rows)',
    $linkedBuilt === [] && (int) $was['visitor']['assignedToID'] === P_A && (int) $was['noteByPerson']['contactedByID'] === P_A
    && (int) $was['card']['assignedToID'] === P_A && (int) $was['taskGiven']['assignedToID'] === P_A
    && (int) $was['slotOfPerson']['assignedToID'] === P_A && (int) $was['swapWaiting']['targetUserID'] === P_A
    && (int) $was['checkin']['checkedOutByID'] === P_A && (int) $was['visitByPerson']['visitedByID'] === P_A
    && (int) $was['visitFollowUp']['followUpAssignedToID'] === P_A && (int) $was['payment']['paidByID'] === P_A
    && (int) $was['visitorIsP']['convertedUserID'] === P_A && (int) $was['meetingViaC']['createdByID'] === P_A,
    json_encode($linkedBuilt));

ge_ok('a VISITOR the person was following up is kept, with their name, contact details and notes; only the worker is detached',
    ge_same($was['visitor'], $now['visitor'], ['assignedToID']) === true && $now['visitor']['assignedToID'] === null
    && $now['visitor']['fullName'] === 'Vera Visitor' && (int) $now['visitor']['createdByID'] === D,
    json_encode($now['visitor']));
ge_ok('...and so are the follow-up notes about that visitor: the person\'s own note stays with its words and loses only its author; a colleague\'s note is untouched',
    ge_same($was['noteByPerson'], $now['noteByPerson'], ['contactedByID']) === true && $now['noteByPerson']['contactedByID'] === null
    && $now['noteByPerson']['summary'] === 'Rang Vera; she will come on Sunday.'
    && $now['noteByOther'] === $was['noteByOther'],
    json_encode([$now['noteByPerson'], $now['noteByOther']]));
ge_ok('ANOTHER PERSON\'S own visitor record (they later became a member) is kept; the erased person is detached as its worker and as who typed it',
    ge_same($was['visitorIsC'], $now['visitorIsC'], ['assignedToID', 'createdByID']) === true
    && (int) $now['visitorIsC']['convertedUserID'] === C && $now['visitorIsC']['assignedToID'] === null
    && $now['visitorIsC']['createdByID'] === null, json_encode($now['visitorIsC']));
ge_ok('the erased person\'s OWN visitor record is deleted, and the notes about them go with it',
    $now['visitorIsP'] === null && $now['noteAboutP'] === null, json_encode([$now['visitorIsP'], $now['noteAboutP']]));
ge_ok('a SALVATION CARD about somebody else is kept whole; only the worker is detached',
    ge_same($was['card'], $now['card'], ['assignedToID']) === true && $now['card']['assignedToID'] === null
    && $now['card']['fullName'] === 'Cal Control' && $now['card']['email'] === 'cal.control@selftest.invalid',
    json_encode($now['card']));
ge_ok('a TASK given to the person is kept and unassigned; a task they created for somebody else is kept, still assigned to that person',
    ge_same($was['taskGiven'], $now['taskGiven'], ['assignedToID']) === true && $now['taskGiven']['assignedToID'] === null
    && (int) $now['taskGiven']['createdByID'] === D && $now['taskGiven']['title'] === 'Ring the plumber'
    && ge_same($was['taskMade'], $now['taskMade'], ['createdByID']) === true && $now['taskMade']['createdByID'] === null
    && (int) $now['taskMade']['assignedToID'] === C, json_encode([$now['taskGiven'], $now['taskMade']]));
ge_ok('a ROTA SLOT the person was filling is kept and unfilled; a slot they set up for somebody else is kept, still filled by that person',
    ge_same($was['slotOfPerson'], $now['slotOfPerson'], ['assignedToID']) === true && $now['slotOfPerson']['assignedToID'] === null
    && ge_same($was['slotOfC'], $now['slotOfC'], ['createdByID']) === true && $now['slotOfC']['createdByID'] === null
    && (int) $now['slotOfC']['assignedToID'] === C, json_encode([$now['slotOfPerson'], $now['slotOfC']]));
ge_ok('a SWAP REQUEST aimed at the person is kept and CANCELLED, not deleted: it still shows who asked, and their message',
    ge_same($was['swapWaiting'], $now['swapWaiting'], ['targetUserID', 'status']) === true
    && $now['swapWaiting']['status'] === 'cancelled' && $now['swapWaiting']['targetUserID'] === null
    && (int) $now['swapWaiting']['requestedByID'] === C && $now['swapWaiting']['requestMessage'] === 'Could you cover me?',
    json_encode($now['swapWaiting']));
ge_ok('...one already accepted keeps its status (that is history), and a request between two other people is untouched',
    ge_same($was['swapAccepted'], $now['swapAccepted'], ['targetUserID']) === true && $now['swapAccepted']['status'] === 'accepted'
    && $now['swapAccepted']['targetUserID'] === null && $now['swapOfOthers'] === $was['swapOfOthers'],
    json_encode([$now['swapAccepted'], $now['swapOfOthers']]));
// 🧬 #709 MADE THE TWO VISIT CLAUSES BELOW LOAD-BEARING, and they were not
//    before. Until 2 November 2026 nothing in the portal could empty a visit's
//    notes at all, so "the notes are still there" was a statement about a thing
//    that could not happen. Now one instruction DOES empty them - through the
//    case - and these two visits are on CAL'S case, not the erased person's, so
//    they are the proof that a worker's own erasure does not destroy a third
//    party's safeguarding record. If the parent column were ever pointed at an
//    actor (`openedByID`, say), these are the clauses that would go red.
// CHANGED by #703 round 2 (the owner's decision D-111, 10 November 2026): it
// used to require the check-out number to be EMPTIED. Who checked a child in or
// out is kept now, by number and name, so both check-ins come through whole.
ge_ok('a CHILD\'S CHECK-IN the person checked OUT, and one they checked IN, are both kept whole - their number AND their name as the helper - while their account is emptied; the child\'s profile is untouched (#703, D-111)',
    $now['checkin'] === $was['checkin'] && (int) $now['checkin']['checkedOutByID'] === P_A
    && $now['checkin']['checkedOutByName'] === 'Pat Erased' && $now['checkin']['checkedInByName'] === 'Cal Control'
    && $now['checkinByPerson'] !== null && $now['checkinByPerson'] === $was['checkinByPerson']
    && (int) $now['checkinByPerson']['checkedInByID'] === P_A && $now['checkinByPerson']['checkedInByName'] === 'Pat Erased'
    && $now['child'] === $was['child']
    && ge_one('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [P_A])['fullName'] === GdprEraser::TOMBSTONE_NAME,
    json_encode(['checkin' => $now['checkin'], 'checkinByPerson' => $now['checkinByPerson']]));
ge_ok('an INVITATION the person ACCEPTED, which holds their own email address, is deleted; one they only SENT to somebody else is kept whole, with only who sent it detached',
    (int) $was['inviteAccepted']['acceptedByID'] === P_A && $now['inviteAccepted'] === null
    && ge_same($was['inviteSent'], $now['inviteSent'], ['createdByID']) === true && $now['inviteSent']['createdByID'] === null
    && (int) $now['inviteSent']['acceptedByID'] === C && $now['inviteSent']['email'] === 'cal.control@selftest.invalid',
    json_encode([$now['inviteAccepted'], $now['inviteSent']]));
ge_ok('a SWAP REQUEST the person ASKED for is kept with its message and cancelled if it was still waiting; one already accepted keeps its status; who asked is detached on both',
    (int) $was['swapAsked']['requestedByID'] === P_A
    && ge_same($was['swapAsked'], $now['swapAsked'], ['requestedByID', 'status']) === true && $now['swapAsked']['requestedByID'] === null
    && $now['swapAsked']['status'] === 'cancelled' && (int) $now['swapAsked']['targetUserID'] === C && $now['swapAsked']['requestMessage'] === 'I am away that week.'
    && ge_same($was['swapAskedDone'], $now['swapAskedDone'], ['requestedByID']) === true && $now['swapAskedDone']['requestedByID'] === null
    && $now['swapAskedDone']['status'] === 'accepted', json_encode([$now['swapAsked'], $now['swapAskedDone']]));
// 🔁 CHANGED BY #723 (3 November 2026). This check used to require the
//    purpose to SURVIVE — "kept, with its times, purpose and status" — because
//    `bookedByID` was in ACTOR_COLUMNS and the guard refused `nullCols` on it.
//    The owner decided the booker is the booking's SUBJECT, so the purpose and
//    the note refusing them are now emptied. The check went red on the change,
//    which is what a behavioural pin is for.
ge_ok('a ROOM BOOKING the person made is kept with its times, resource and status, and loses who booked it, their stated reason AND the note refusing them (#723)',
    (int) $was['booking']['bookedByID'] === P_A
    && $was['booking']['purpose'] === 'Welcome team supper'
    && $was['booking']['declineReason'] === 'Too close to the harvest supper.'
    && ge_same($was['booking'], $now['booking'], ['bookedByID', 'purpose', 'declineReason']) === true
    && $now['booking']['bookedByID'] === null
    && $now['booking']['purpose'] === null
    && $now['booking']['declineReason'] === null
    && $now['booking']['status'] === 'pending',
    json_encode(['before' => $was['booking'], 'after' => $now['booking']]));
// 🛡️ THE CONTROL, and it is the half that stops real harm. `approvedByID` is
//    still an actor column: emptying text on it would wipe the purpose of
//    every booking this person ever approved, which belongs to whoever made
//    it. Without this row the reclassification could have been widened to
//    both columns and nothing would have noticed.
ge_ok('...while a booking SOMEBODY ELSE made and this person only APPROVED keeps its purpose; only the approver is detached (#723)',
    (int) $was['bookingApproved']['approvedByID'] === P_A
    && (int) $was['bookingApproved']['bookedByID'] === C
    && ge_same($was['bookingApproved'], $now['bookingApproved'], ['approvedByID']) === true
    && $now['bookingApproved']['approvedByID'] === null
    && (int) $now['bookingApproved']['bookedByID'] === C
    && $now['bookingApproved']['purpose'] === 'Cal wants the hall for a baby shower',
    json_encode(['before' => $was['bookingApproved'], 'after' => $now['bookingApproved']]));
// 📦 #492 PART 2 (3 November 2026). Same shape as the two booking checks
//    above, on a different table and for the same reason: the borrower is the
//    person a loan record is ABOUT, so `counterpartyUserID` left
//    ACTOR_COLUMNS and the contact details typed about them are emptied.
ge_ok('a LOAN THE PERSON BORROWED keeps which item went out, its status and the organisation\'s note, and loses the account link AND the telephone number typed about them (#492 part 2)',
    (int) $was['loanBorrowed']['counterpartyUserID'] === P_A
    && $was['loanBorrowed']['counterpartyContact'] === '07700 900123'
    && ge_same($was['loanBorrowed'], $now['loanBorrowed'], ['counterpartyUserID', 'counterpartyContact']) === true
    && $now['loanBorrowed']['counterpartyUserID'] === null
    && $now['loanBorrowed']['counterpartyContact'] === null
    && (int) $now['loanBorrowed']['assetID'] === (int) $was['loanBorrowed']['assetID']
    && $now['loanBorrowed']['status'] === 'returned'
    && $now['loanBorrowed']['notes'] === 'Borrowed the PA speaker for the youth weekend.',
    json_encode(['before' => $was['loanBorrowed'], 'after' => $now['loanBorrowed']]));
// 🛡️ THE CONTROL, and it is the half that stops real harm. `approvedByID` and
//    `requestedByID` are still actor columns: emptying text on either would
//    wipe the contact details of every loan this person ever approved or
//    asked for, and those details belong to whoever borrowed the item.
//    Without this row the reclassification could have been widened to both
//    columns and nothing would have noticed.
ge_ok('...while a loan SOMEBODY ELSE borrowed, which this person only APPROVED and ASKED FOR, keeps that borrower\'s number and contact details; only the approver and the requester are detached (#492 part 2)',
    (int) $was['loanApproved']['approvedByID'] === P_A
    && (int) $was['loanApproved']['requestedByID'] === P_A
    && (int) $was['loanApproved']['counterpartyUserID'] === C
    && ge_same($was['loanApproved'], $now['loanApproved'], ['approvedByID', 'requestedByID']) === true
    && $now['loanApproved']['approvedByID'] === null
    && $now['loanApproved']['requestedByID'] === null
    && (int) $now['loanApproved']['counterpartyUserID'] === C
    && $now['loanApproved']['counterpartyContact'] === '07700 900456',
    json_encode(['before' => $was['loanApproved'], 'after' => $now['loanApproved']]));
// 🏷️ And the case the catalogue's reason describes as out of reach: a loan to
//    somebody with no account. Nothing on the row names the erased person as
//    the borrower, so the outside person's typed name and contact details must
//    come through untouched — an administrator clears those on the loan. This
//    is also the row that would be destroyed if `nullCols` were ever moved on
//    to the approver's instruction.
ge_ok('...and a loan to somebody OUTSIDE the organisation, which this person approved, keeps that outsider\'s typed name and contact details (#492 part 2)',
    $was['loanOutside']['counterpartyUserID'] === null
    && (int) $was['loanOutside']['approvedByID'] === P_A
    && ge_same($was['loanOutside'], $now['loanOutside'], ['approvedByID']) === true
    && $now['loanOutside']['approvedByID'] === null
    && $now['loanOutside']['counterpartyName'] === 'St Swithun\'s, next door'
    && $now['loanOutside']['counterpartyContact'] === 'office@stswithuns.selftest.invalid',
    json_encode(['before' => $was['loanOutside'], 'after' => $now['loanOutside']]));
ge_ok('a CHILD\'S EVENT REGISTRATION that somebody else submitted and the person only REVIEWED is kept, with the child\'s name and medical details; only the reviewer is detached',
    (int) $was['registration']['reviewedByID'] === P_A && ge_same($was['registration'], $now['registration'], ['reviewedByID']) === true
    && $now['registration']['reviewedByID'] === null && (int) $now['registration']['submittedByUserID'] === C
    && $now['registration']['fullName'] === 'Kit Control' && $now['registration']['medicalNotes'] === $was['registration']['medicalNotes']
    && $now['registration']['medicalNotes'] !== null, json_encode($now['registration']));
// 📝 #492 PART 3 (3 November 2026). The fault the issue was about, and its
//    mirror. The first row is a registration the erased person only TYPED IN
//    for somebody else's child: before migration 246 the erasure deleted it,
//    taking the child's name, date of birth, allergies and medical notes with
//    it. It must now survive with the volunteer merely detached.
ge_ok('a CHILD\'S EVENT REGISTRATION the person TYPED IN FOR SOMEBODY ELSE is KEPT, with the child\'s name, medical notes and parent\'s telephone number; only the person who typed it is detached (#492 part 3)',
    (int) $was['registrationTyped']['submittedByUserID'] === P_A
    && (int) $was['registrationTyped']['registeredForUserID'] === C
    && $now['registrationTyped'] !== null
    && ge_same($was['registrationTyped'], $now['registrationTyped'], ['submittedByUserID']) === true
    && $now['registrationTyped']['submittedByUserID'] === null
    && (int) $now['registrationTyped']['registeredForUserID'] === C
    && $now['registrationTyped']['fullName'] === 'Kit Control'
    && $now['registrationTyped']['medicalNotes'] === 'Carries an inhaler.'
    && $now['registrationTyped']['parentPhone'] === '07700 900789',
    json_encode(['before' => $was['registrationTyped'], 'after' => $now['registrationTyped']]));
// 🗑️ And the other way round, which is what proves the delete follows the
//    SUBJECT rather than the typist: a registration that IS the person's own,
//    typed in by somebody else, is DELETED.
ge_ok('...while a registration that IS the person\'s own, typed in by somebody else, is DELETED with its medical notes (#492 part 3)',
    (int) $was['registrationOwn']['registeredForUserID'] === P_A
    && (int) $was['registrationOwn']['submittedByUserID'] === C
    && $was['registrationOwn']['medicalNotes'] === 'Allergic to penicillin.'
    && $now['registrationOwn'] === null,
    json_encode(['before' => $was['registrationOwn'], 'after' => $now['registrationOwn']]));
// CHANGED by #703 (the owner's decision D-016, 3 November 2026). A visit the
// person MADE used to lose their number; D-016 rules that out, so it is now
// kept WHOLE - number and name - while the person's own account is emptied.
// The account half is the point: a kept number alone would point at
// "[Deleted User]", so only `visitedByName` makes the name survive.
$accountNow = ge_one('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [P_A]);
ge_ok('a PASTORAL CASE about somebody else is untouched; a visit the person MADE is kept whole, their number AND their name, while their own account is emptied (#703, D-016); a visit whose follow-up was given to them loses only that number',
    $now['case'] === $was['case']
    && $now['visitByPerson'] === $was['visitByPerson'] && (int) $now['visitByPerson']['visitedByID'] === P_A
    && $now['visitByPerson']['visitedByName'] === 'Pat Erased' && $now['visitByPerson']['notes'] === 'Visited Cal at home.'
    && $accountNow['fullName'] === GdprEraser::TOMBSTONE_NAME
    && ge_same($was['visitFollowUp'], $now['visitFollowUp'], ['followUpAssignedToID']) === true
    && $now['visitFollowUp']['followUpAssignedToID'] === null && (int) $now['visitFollowUp']['visitedByID'] === D
    && $now['visitFollowUp']['visitedByName'] === 'Dee Control',
    json_encode([$now['case'], $now['visitByPerson'], $now['visitFollowUp'], $accountNow]));
// 🛡️ #703 (D-016): the safeguarding check the person RECORDED. Until #703 the
//    derived "who handled it" instruction emptied `recordedByID`; it is now
//    kept, and so is the name, which is what survives the emptied account.
// 🧾 #703 round 2 (D-110): a pastoral case the person OPENED, about Cal.
ge_ok('a PASTORAL CASE the person OPENED, about somebody else, is kept whole, with their number AND their name as the one who opened it (#703, D-110)',
    $now['caseOpened'] !== null && $now['caseOpened'] === $was['caseOpened']
    && (int) $now['caseOpened']['openedByID'] === P_A && $now['caseOpened']['openedByName'] === 'Pat Erased'
    && (int) $now['caseOpened']['personUserID'] === C && $now['caseOpened']['summary'] === 'Cal has been bereaved.',
    json_encode(['before' => $was['caseOpened'], 'after' => $now['caseOpened']]));
ge_ok('a DBS CHECK the person RECORDED for somebody else is kept whole, with their number AND their name as the one who recorded it (#703, D-016)',
    $now['dbsByPerson'] !== null && $now['dbsByPerson'] === $was['dbsByPerson']
    && (int) $now['dbsByPerson']['recordedByID'] === P_A && $now['dbsByPerson']['recordedByName'] === 'Pat Erased'
    && (int) $now['dbsByPerson']['userID'] === C && $now['dbsByPerson']['notes'] === 'Enhanced check seen in person.',
    json_encode(['before' => $was['dbsByPerson'], 'after' => $now['dbsByPerson']]));
ge_ok('ANOTHER PERSON\'S MONEY RECORDS are untouched, byte for byte: their gift, their Gift Aid declaration and their expense claim',
    $now['giftOfC'] !== null && $now['giftOfC'] === $was['giftOfC'] && $now['giftAidOfC'] !== null
    && $now['giftAidOfC'] === $was['giftAidOfC'] && $now['claimOfC'] !== null && $now['claimOfC'] === $was['claimOfC'],
    json_encode([$now['giftOfC'], $now['giftAidOfC'], $now['claimOfC']]));
ge_ok('a PAYMENT the person entered against somebody else\'s expense claim is kept, with its amount, method and reference; only who entered it is cleared',
    ge_same($was['payment'], $now['payment'], ['paidByID']) === true && $now['payment']['paidByID'] === null
    && $now['payment']['payAmount'] === $was['payment']['payAmount'] && $now['payment']['payAmount'] !== null,
    json_encode($now['payment']));
// CHANGED by roll-out package A2b: a name typed by hand on the gift
// (`donorName`) now goes with the donor's number. It used to stay.
ge_ok('the person\'s own PLEDGE is deleted; the gift given towards it is kept with its amount, date and campaign, and loses the donor (number and typed name) and the pledge link; their Gift Aid declaration is unchanged',
    $now['pledge'] === null && ge_same($was['giftToPledge'], $now['giftToPledge'], ['donorID', 'donorName', 'pledgeID']) === true
    && $now['giftToPledge']['donorID'] === null && $now['giftToPledge']['donorName'] === null && $was['giftToPledge']['donorName'] !== null
    && $now['giftToPledge']['pledgeID'] === null
    && $now['giftToPledge']['amountPence'] === $was['giftToPledge']['amountPence']
    && $now['giftToPledge']['campaignID'] === $was['giftToPledge']['campaignID']
    && $now['giftAidOfPerson'] !== null && $now['giftAidOfPerson'] === $was['giftAidOfPerson'],
    json_encode([$now['pledge'], $now['giftToPledge'], $now['giftAidOfPerson']]));
ge_ok('ZOOM: the person\'s own connection and the meeting made through it are gone; a meeting they made through somebody else\'s connection is kept, and that connection is untouched',
    $now['zoomOfPerson'] === null && $now['meetingViaPerson'] === null && $now['zoomOfC'] === $was['zoomOfC']
    && ge_same($was['meetingViaC'], $now['meetingViaC'], ['createdByID']) === true && $now['meetingViaC']['createdByID'] === null,
    json_encode([$now['zoomOfPerson'], $now['meetingViaPerson'], $now['meetingViaC']]));

// =============================================================================
ge_section('4', 'Nothing else in the whole database changed');
// =============================================================================
$printsAfterA = ge_snapshot();
// Roll-out package A2b. An erasure now ADDS rows: one kept-donor row for each
// organisation that keeps the person's name. They are the person's own, so
// they are allowed - and counted, so that "allowed" cannot hide a row too many.
$keptRowsA = ge_q('SELECT keptDonorID, siteID, fullName, clearedAt FROM tblGivingKeptDonors WHERE donorID = ? AND erasureRequestID = ? ORDER BY siteID', 'ii', [P_A, REQ_A]);
foreach ($keptRowsA as $keptRow) {
    $worldA['allowed'][ge_keyText('tblGivingKeptDonors', ['keptDonorID' => (int) $keptRow['keptDonorID']])] = true;
}
$keepingSitesA = array_values(array_filter($worldA['givingLines'], static fn (array $l): bool => $l[0] === 'GivingRecords' && $l[1] === ['retain']));
ge_ok('the erasure added exactly one kept-donor row for each organisation that keeps something (' . count($keepingSitesA)
    . '), each holding the person\'s REAL name, and none for an organisation that keeps nothing',
    count($keptRowsA) === count($keepingSitesA) && count($keptRowsA) >= 2
    && count(array_filter($keptRowsA, static fn (array $r): bool => $r['fullName'] === 'Pat Erased' && $r['clearedAt'] === null)) === count($keptRowsA)
    && array_map(static fn (array $r): string => 'organisation #' . $r['siteID'], $keptRowsA) === array_column($keepingSitesA, 2),
    json_encode($keptRowsA));
$unexpectedA  = ge_unexpectedChanges($printsBeforeA, $printsAfterA, $worldA['allowed']);
ge_ok('every row of every table that is not the person\'s own is byte-for-byte unchanged (' . count($printsAfterA) . ' rows compared)',
    $unexpectedA === [], implode('; ', array_slice($unexpectedA, 0, 10)));
$changedCount = 0;
foreach ($printsBeforeA as $key => $print) {
    if (($printsAfterA[$key] ?? null) !== $print) {
        $changedCount++;
    }
}
ge_ok('...and the comparison is not empty-handed: the person\'s own rows DID change (' . $changedCount . ' rows)',
    $changedCount >= $instructionCount - $keptCount, (string) $changedCount);
$demoNow = [
    'account'      => ge_row($worldA['demo']['account']),
    'membership'   => ge_row($worldA['demo']['membership']),
    'announcement' => ge_row($worldA['demo']['announcement']),
];
ge_ok('Demo Data list (#498): the two entries pointing at the person are gone; the announcement with the same number stays',
    $demoNow['account'] === null && $demoNow['membership'] === null && $demoNow['announcement'] !== null, json_encode($demoNow));
$logNow = ge_row($worldA['emailLog']);
ge_ok('the email send log: the person\'s address is gone and the other recipient\'s is still there',
    $logNow !== null && $logNow['toRecipients'] === '[erased], dee.control@selftest.invalid', json_encode($logNow));
ge_ok('the giving statement PDF: the person\'s file is deleted and another person\'s file is still there',
    is_file($worldA['file']) === false && is_file($controlFile) === true);
// 🧹 #721, and this is the decisive check for the privacy half of it. A
//    statement holds the donor's name, home address and every gift they have
//    made. Since #711 the writer renames a temporary into place, so a killed
//    process leaves `statement-<id>-2024.pdf.part-…` behind — and the glob was
//    `statement-<id>-*.pdf`, which did NOT match it. Planting that pattern back
//    is what proves this check: with `*.pdf` the file survives an erasure.
//
//    The control is what stops the widened glob over-reaching: donor 7's
//    pattern must not reach donor 70's file, which the dashes either side of
//    the number already prevent, and C's own statement must be untouched.
ge_ok('A PART-WRITTEN statement an interrupted run left behind IS reached by the erasure too (#721), and another person\'s file is still there',
    is_file($GLOBALS['ge_partStatement'][P_A]) === false
    && is_file($GLOBALS['ge_partStatement'][C] ?? '/nonexistent') === true,
    json_encode([
        'the erased person\'s part file' => $GLOBALS['ge_partStatement'][P_A],
        'still there' => is_file($GLOBALS['ge_partStatement'][P_A]),
        'the control\'s part file still there' => is_file($GLOBALS['ge_partStatement'][C] ?? '/nonexistent'),
    ]));

// -----------------------------------------------------------------------------
ge_section('4b', 'No delete can cascade into a record that must be kept');
// -----------------------------------------------------------------------------
// The made-up rows are not linked to each other, so this asks the database
// for its own rules instead: starting from every table an instruction deletes
// from, follow each "delete the children too" link, as far as it goes.
$catalogueFile = require $coreDir . 'personal-data-catalogue.php';
$mustKeep = ['tblUsers', 'tblErasureRequest', 'tblErasureAudit', 'tblGivingEntry', 'tblPayment', 'tblExpenseClaims', 'tblKidProfiles'];
foreach ($catalogueFile as $table => $meta) {
    // CHANGED by roll-out package A2a: 'unlink' tables count as kept too.
    // Only 'retain' did, and that is how the cascade from a person's Zoom
    // connection into `tblZoomMeeting` (which the list said was kept) went
    // unseen. A table that is BOTH deleted from and kept (group memberships:
    // the person's own rows go, rows they merely added stay) is left out,
    // because a delete "reaching" the table it is aimed at says nothing.
    if (in_array(($meta['decision'] ?? ''), ['retain', 'unlink'], true) === true) {
        $mustKeep[] = (string) $table;
    }
}
$cascades = [];
$emptied  = [];
foreach (ge_q(
    "SELECT r.REFERENCED_TABLE_NAME AS parent, r.TABLE_NAME AS child, r.DELETE_RULE AS rule, k.COLUMN_NAME AS col "
    . "FROM information_schema.REFERENTIAL_CONSTRAINTS r JOIN information_schema.KEY_COLUMN_USAGE k "
    . "ON k.CONSTRAINT_SCHEMA = r.CONSTRAINT_SCHEMA AND k.CONSTRAINT_NAME = r.CONSTRAINT_NAME AND k.TABLE_NAME = r.TABLE_NAME "
    . "WHERE r.CONSTRAINT_SCHEMA = DATABASE() AND r.DELETE_RULE IN ('CASCADE', 'SET NULL') "
    . "ORDER BY r.REFERENCED_TABLE_NAME, r.TABLE_NAME, k.COLUMN_NAME"
) as $link) {
    if ($link['rule'] === 'CASCADE') {
        $cascades[$link['parent']][$link['child']] = true;
    } else {
        $emptied[$link['parent']][] = $link['child'] . '.' . $link['col'];
    }
}
$deleteFrom = [];
foreach ($worldA['instructions'] as $instruction) {
    if ($instruction['action'] === 'delete') {
        $deleteFrom[(string) $instruction['table']] = true;
    }
}
// Every table a delete can reach: the ones deleted from, and everything the
// database then deletes below them, as far as it goes.
$reached = $deleteFrom;
$queue   = array_keys($deleteFrom);
$dragged = [];
while ($queue !== []) {
    $parent = array_shift($queue);
    foreach (array_keys($cascades[$parent] ?? []) as $child) {
        if (in_array($child, $mustKeep, true) === true && isset($deleteFrom[$child]) === false) {
            $dragged[$parent . ' -> ' . $child] = true;
        }
        if (isset($reached[$child]) === false) {
            $reached[$child] = true;
            $queue[]         = $child;
        }
    }
}
$dragged = array_keys($dragged);
sort($dragged);
$allowedCascades = array_keys(CASCADES_INTO_KEPT_TABLES);
sort($allowedCascades);
$cascadeCount = array_sum(array_map('count', $cascades));
ge_ok('the database\'s cascade rules were read (more than 100 of them)', $cascadeCount > 100, (string) $cascadeCount);
ge_ok('a delete reaches a KEPT table (kept on purpose, or kept with the name removed) only in the ' . count($allowedCascades)
    . ' named cases, each with its reason',
    $dragged === $allowedCascades && in_array('', CASCADES_INTO_KEPT_TABLES, true) === false,
    'not on the list: ' . implode('; ', array_diff($dragged, $allowedCascades)) . ' | on the list but no longer true: '
    . implode('; ', array_diff($allowedCascades, $dragged)));
// And the quieter kind: the row is kept, but the database empties a link on
// it because the row it pointed at was deleted (a gift losing its pledge).
$unlinked = [];
foreach (array_keys($reached) as $parent) {
    foreach ($emptied[$parent] ?? [] as $childColumn) {
        $child = explode('.', $childColumn)[0];
        if (in_array($child, $mustKeep, true) === true && isset($deleteFrom[$child]) === false) {
            $unlinked[$parent . ' -> ' . $childColumn] = true;
        }
    }
}
$unlinked = array_keys($unlinked);
sort($unlinked);
$allowedUnlinks = array_keys(EMPTIED_LINKS_ON_KEPT_TABLES);
sort($allowedUnlinks);
ge_ok('a delete empties a link on a KEPT table\'s rows only in the ' . count($allowedUnlinks) . ' named cases, each with its reason',
    $unlinked === $allowedUnlinks && in_array('', EMPTIED_LINKS_ON_KEPT_TABLES, true) === false,
    'not on the list: ' . implode('; ', array_diff($unlinked, $allowedUnlinks)) . ' | on the list but no longer true: '
    . implode('; ', array_diff($allowedUnlinks, $unlinked)));

// -----------------------------------------------------------------------------
ge_section('4c', 'No account number of the erased person is left anywhere, except where a named list says so');
// -----------------------------------------------------------------------------
// Every column that can hold an account number was given the person's: the
// columns an instruction matches on by ge_buildWorld(), every other one by
// ge_buildEveryPersonColumn(). Which of them still hold it?
$stillNamed = [];
foreach ($worldA['rows'] as $tracked) {
    $instruction = $worldA['instructions'][$tracked['i']];
    $column      = (string) $instruction['userCol'];
    $row         = ge_row($tracked['ref']);
    if ($tracked['kind'] === 'R1' && $instruction['table'] !== 'tblUsers' && $column !== '' && $row !== null
        && $row[$column] !== null && (int) $row[$column] === P_A
    ) {
        $stillNamed[$instruction['table'] . '.' . $column] = true;
    }
}
$unreachedGone = [];
foreach ($everyColumnA['rows'] as $tracked) {
    $column = explode('.', $tracked['where'])[1];
    $row    = ge_row($tracked['ref']);
    if ($row === null) {
        $unreachedGone[] = $tracked['where'];
    } elseif ($row[$column] !== null && (int) $row[$column] === P_A) {
        $stillNamed[$tracked['where']] = true;
    }
}
$stillNamed = array_keys($stillNamed);
sort($stillNamed);
$knownStillNamed = array_merge(...array_values(KNOWN_STILL_NAMED));
sort($knownStillNamed);
$untried = $everyColumnA['untried'];
sort($untried);
echo '   ' . count($everyColumnA['rows']) . ' more rows were made, one for each person column that no instruction matches on; '
    . count($untried) . " column(s) could not be given one.\n";
// How many different columns were given the person's number: one for each
// column an instruction matches on, and one for each column nothing matches.
// (CHANGED on 11 October 2026: this used to require at least 20 columns that
// NOTHING matched on, which was true while #492 was open. Building #492 took
// that to seven, so the floor is now on the total, which is what the check is
// for: that the whole database was covered.)
$columnsTried = [];
foreach ($worldA['instructions'] as $instruction) {
    if ((string) $instruction['userCol'] !== '') {
        $columnsTried[$instruction['table'] . '.' . $instruction['userCol']] = true;
    }
}
foreach ($everyColumnA['rows'] as $tracked) {
    $columnsTried[$tracked['where']] = true;
}
ge_ok('the person\'s number was put in every person column of every table (' . count($columnsTried)
    . ' columns), apart from an exact list of ' . count(COULD_NOT_BE_TRIED) . ' that could not be tried',
    count($columnsTried) >= 190 && $untried === COULD_NOT_BE_TRIED && $unreachedGone === [],
    'could not be tried: ' . json_encode($untried) . ' | rows that vanished: ' . json_encode($unreachedGone));
// Found by the SHAPE of its name alone (not on GdprEraser's list, not linked
// by the database): each such column must be a known look-alike, with its
// reason. Anything else is a person column nobody has dealt with.
$shapeOnly = [];
$linked    = [];
foreach (ge_q(
    "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.KEY_COLUMN_USAGE "
    . "WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'tblUsers' AND REFERENCED_COLUMN_NAME = 'userID'"
) as $row) {
    $linked[$row['t'] . '.' . $row['c']] = true;
}
$shapedCount = 0;
foreach (ge_q(
    "SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
    . "AND DATA_TYPE IN ('int', 'bigint', 'mediumint') ORDER BY TABLE_NAME, COLUMN_NAME"
) as $row) {
    if (preg_match(PERSON_COLUMN_SHAPE, (string) $row['c']) !== 1 || str_starts_with((string) $row['t'], 'selftest_') === true) {
        continue;
    }
    $shapedCount++;
    if (in_array($row['c'], GdprEraser::LINK_COLUMNS, true) === false && isset($linked[$row['t'] . '.' . $row['c']]) === false) {
        $shapeOnly[] = $row['t'] . '.' . $row['c'];
    }
}
sort($shapeOnly);
$lookAlikes = array_keys(LOOKS_LIKE_A_PERSON_COLUMN_AND_IS_NOT);
sort($lookAlikes);
ge_ok('person columns are also looked for by the SHAPE of their name (' . $shapedCount . ' columns have it): the only ones that are on no list and have no link are the '
    . count($lookAlikes) . ' named look-alikes',
    $shapedCount > 150 && $shapeOnly === $lookAlikes,
    'looks like a person column, on no list, no link, and not a named look-alike: ' . implode(', ', array_diff($shapeOnly, $lookAlikes))
    . ' | named as a look-alike but no longer one: ' . implode(', ', array_diff($lookAlikes, $shapeOnly)));
// The one place an account number is kept as TEXT. Pinned, not built.
$stepNow = ge_row($stepForPerson);
ge_ok('PINNED, not built: a step of an approval route given to the person by name still holds their number as text ('
    . implode(', ', array_keys(TEXT_THAT_CAN_HOLD_AN_ACCOUNT_NUMBER)) . '). When that is decided and built, this check and its list must change',
    array_keys(TEXT_THAT_CAN_HOLD_AN_ACCOUNT_NUMBER) === ['tblWorkflowSteps.assigneeValue'] && $stepNow !== null
    && $stepNow['assigneeType'] === 'user' && $stepNow['assigneeValue'] === (string) P_A, json_encode($stepNow));
ge_ok('after the erasure, the columns that still hold the person\'s number are EXACTLY the named list (' . count($knownStillNamed) . ' columns)',
    $stillNamed === $knownStillNamed,
    'still named and NOT on the list: ' . implode(', ', array_diff($stillNamed, $knownStillNamed))
    . ' | on the list but no longer named: ' . implode(', ', array_diff($knownStillNamed, $stillNamed)));

// 🔢 #927: the LABEL a member reads beside each anonymised kind of record
//    (GdprEraser::inventoryWords(), worked out from inventory()'s
//    `keepsNumber`) must agree with what the real run left. The truth here is
//    MEASURED, from the rows above - which columns of an anonymise instruction
//    still hold the person's number - not read from the rule that made the
//    label. Request erasure used to call an expense claim "kept, with some
//    details about you removed" while the run left the claimant's number on
//    it on purpose (D-113). Per TABLE, because inventory() lists rows and not
//    columns: a table counts as keeping the number when any anonymise
//    instruction of it does. The giving tables are worded from the giving
//    outlook, the account row IS the number, and the person's own request is
//    added by hand; each of those is pinned elsewhere, so they are left out.
//    WHAT THIS CANNOT TELL, found by #927's check round 1: a RULE from a
//    hard-coded answer. On a fresh schema "the column cannot be emptied" and
//    "the table is tblExpenseClaims" pick the same rows, so
//    `keepsNumber = ($table === 'tblExpenseClaims')` passes here.
//    tools/erasure-pages-selftest.php makes that column emptiable for one
//    request and requires the label to follow; that is the check for it.
$labelSays = [];
foreach ($inventoryBeforeA as $held) {
    if ($held['action'] !== 'anonymise' || in_array($held['table'], ['tblGivingEntry', 'tblCountEnvelopes', 'tblGiftAidDeclaration', 'tblUsers', 'tblErasureRequest'], true) === true) {
        continue;
    }
    $labelSays[$held['table']] = ($labelSays[$held['table']] ?? false) || $held['keepsNumber'] === true;
}
$runLeft = [];
foreach ($worldA['instructions'] as $instruction) {
    $key = $instruction['table'] . '.' . (string) $instruction['userCol'];
    if ($instruction['action'] === 'anonymise' && isset($labelSays[$instruction['table']]) === true) {
        $runLeft[$instruction['table']] = ($runLeft[$instruction['table']] ?? false) || in_array($key, $stillNamed, true);
    }
}
ksort($labelSays);
ksort($runLeft);
$labelWrong = array_keys(array_filter($labelSays, static fn (bool $says, string $t): bool => ($runLeft[$t] ?? null) !== $says, ARRAY_FILTER_USE_BOTH));
ge_ok('#927: for every anonymised kind of record, the label on Request erasure and My data says the account number stays EXACTLY where the run really left it (' . count($labelSays)
    . ' kinds; ' . count(array_filter($labelSays)) . ' keep it, among them the expense claim)',
    $labelSays !== [] && $labelWrong === [] && ($labelSays['tblExpenseClaims'] ?? false) === true && in_array(false, $labelSays, true) === true
    && GdprEraser::inventoryWords(['action' => 'anonymise', 'keepsNumber' => true]) === 'kept, with some details about you removed but still carrying your account number',
    'label and run disagree on: ' . implode(', ', $labelWrong) . ' | label says it stays on: '
    . implode(', ', array_keys(array_filter($labelSays))) . ' | the run left it on: ' . implode(', ', array_keys(array_filter($runLeft))));

// =============================================================================
ge_section('5', 'The tables #535 was about, each by name');
// =============================================================================
$named = [
    ['tblRecording', 'uploadedByID'], ['tblRecording', 'presenterID'], ['tblAssetAudit', 'actorUserID'],
    ['tblAssetScanLog', 'actorUserID'], ['tblExternalFeedRuns', 'triggeredByID'], ['tblServicePlanItem', 'presenterID'],
    ['tblLiveChatMessages', 'moderatedByID'],
];
foreach ($named as [$table, $col]) {
    $found = ge_find($worldA, $table, $col);
    $now   = $found === null ? null : ge_row($found['ref']);
    $was   = $found === null ? null : $beforeRowsA[$found['n']];
    ge_ok($table . '.' . $col . ': the record is kept, and the person\'s number is emptied',
        $found !== null && $found['action'] === 'anonymise' && $was !== null && (int) $was[$col] === P_A
        && $now !== null && $now[$col] === null, json_encode([$found['action'] ?? 'no instruction', $now]));
}
$viewer = ge_find($worldA, 'tblCareAccessLog', 'viewerID');
ge_ok('tblCareAccessLog.viewerID: the line saying the person opened a file is deleted',
    $viewer !== null && $viewer['action'] === 'delete' && $beforeRowsA[$viewer['n']] !== null && ge_row($viewer['ref']) === null);
$chat = ge_find($worldA, 'tblLiveChatMessages', 'moderatedByID');
$chatNow = $chat === null ? null : ge_row($chat['ref']);
$chatWas = $chat === null ? null : $beforeRowsA[$chat['n']];
ge_ok('tblLiveChatMessages: the sender\'s typed name, address and message are untouched (they belong to somebody else)',
    $chatNow !== null && $chatNow['displayName'] === $chatWas['displayName'] && $chatNow['senderIP'] === $chatWas['senderIP']
    && $chatNow['body'] === $chatWas['body'], json_encode($chatNow));

// -----------------------------------------------------------------------------
ge_section('5b', 'The records that must never be lost, each by name');
// -----------------------------------------------------------------------------
foreach ([['tblGivingEntry', 'donorID'], ['tblPayment', 'userID'], ['tblExpenseClaims', 'userID']] as [$table, $col]) {
    $found = ge_find($worldA, $table, $col);
    $now   = $found === null ? null : ge_row($found['ref']);
    $was   = $found === null ? null : $beforeRowsA[$found['n']];
    $same  = $now !== null;
    foreach ((array) $now as $name => $value) {
        // `updatedAt` is stamped by the database itself whenever a row is
        // saved, so it is the one other column allowed to differ.
        // CHANGED by roll-out package A2b: on a gift, a name typed by hand
        // (`donorName`) goes with the number, as the owner asked. It used
        // to be left on the row.
        if ($name !== $col && $name !== 'updatedAt' && ($table !== 'tblGivingEntry' || $name !== 'donorName') && $value !== $was[$name]) {
            $same = false;
        }
    }
    ge_ok($table . ': the row and every amount on it stay; only the person\'s own number may go',
        $found !== null && $same === true, json_encode([$was, $now]));
}
foreach ([['tblDbsChecks', 'userID'], ['tblAnonymousCheckins', '']] as [$table, $col]) {
    $found = ge_find($worldA, $table, $col);
    ge_ok($table . ': kept, and not one column changed',
        $found !== null && $found['action'] === 'retain' && ge_row($found['ref']) === $beforeRowsA[$found['n']]);
}
// CHANGED by roll-out package A2a, and CHANGED BACK by #703 in a different
// shape. A2a emptied the visitor's number; D-016 (the owner, 3 November 2026)
// keeps it, AND the name written on the visit, so this is now "kept, and not
// one column changed" - but checked by name here rather than in the loop
// above, so the reason for it stays beside it.
$careVisit = ge_find($worldA, 'tblCareVisit', 'visitedByID');
ge_ok('tblCareVisit: a visit the person made is kept, and not one column changed - their number and the name written on it stay (#703, D-016)',
    $careVisit !== null && $careVisit['action'] === 'retain' && ge_row($careVisit['ref']) !== null
    && ge_row($careVisit['ref']) === $beforeRowsA[$careVisit['n']]
    && (int) ge_row($careVisit['ref'])['visitedByID'] === P_A,
    json_encode($careVisit === null ? null : ge_row($careVisit['ref'])));
// Roll-out decision 8 (Salem874, 11 October 2026): kept for tax reasons. It
// was DELETED on erasure until then, so this is checked by name.
$giftAid     = ge_find($worldA, 'tblGiftAidDeclaration', 'donorID');
$giftAidLine = array_values(array_filter($auditA, static fn (array $l): bool => $l['tableName'] === 'tblGiftAidDeclaration'));
// CHANGED by roll-out package A2b: the line used to have to name the United
// Kingdom's tax office. The product is used in any country, so it must NOT
// name one any more, nor a number of years; it points at the giving-records
// line, which carries the organisation's own date.
ge_ok('tblGiftAidDeclaration: the declaration is kept, not one column changed, and the audit trail says it was kept on purpose, without naming one country\'s tax office or a number of years',
    $giftAid !== null && $giftAid['action'] === 'retain' && $beforeRowsA[$giftAid['n']] !== null
    && ge_row($giftAid['ref']) === $beforeRowsA[$giftAid['n']]
    && count($giftAidLine) === 1 && $giftAidLine[0]['action'] === 'retain'
    && str_contains((string) $giftAidLine[0]['details'], 'kept on purpose')
    && str_contains((string) $giftAidLine[0]['details'], 'keep-until date')
    && str_contains((string) $giftAidLine[0]['details'], 'GivingRecords')
    && preg_match('/HMRC|six years|6 years/i', (string) $giftAidLine[0]['details']) !== 1,
    json_encode([$giftAid['action'] ?? 'no instruction', $giftAid === null ? null : ge_row($giftAid['ref']), $giftAidLine]));
$statement = ge_find($worldA, 'tblGivingStatementLog', 'donorID');
$statementNow = $statement === null ? null : ge_row($statement['ref']);
$statementWas = $statement === null ? null : $beforeRowsA[$statement['n']];
ge_ok('tblGivingStatementLog: kept with its totals and period; only the mailed-to address is emptied',
    $statementNow !== null && $statementNow['emailedTo'] === null && $statementWas['emailedTo'] !== null
    && (int) $statementNow['donorID'] === P_A && $statementNow['totalPence'] === $statementWas['totalPence']
    && $statementNow['periodKey'] === $statementWas['periodKey'], json_encode($statementNow));
$kid = ge_find($worldA, 'tblKidProfiles', 'parentUserID');
$kidNow = $kid === null ? null : ge_row($kid['ref']);
$kidWas = $kid === null ? null : $beforeRowsA[$kid['n']];
ge_ok('tblKidProfiles: the child\'s record stays with its name and medical notes; only the parent link is emptied',
    $kidNow !== null && $kidNow['parentUserID'] === null && $kidNow['fullName'] === $kidWas['fullName']
    && $kidNow['medicalNotes'] === $kidWas['medicalNotes'], json_encode($kidNow));

// -----------------------------------------------------------------------------
ge_section('5c', 'The send log: only an entry that IS the address is replaced (roll-out package A2a)');
// -----------------------------------------------------------------------------
// The step used to replace the text wherever it appeared, so erasing
// pat.erased@... also rewrote somebody else's xpat.erased@... .
$besideLonger = ge_row($logBesideLonger);
$onlyLonger   = ge_row($logOnlyLonger);
ge_ok('a LONGER address that merely contains the person\'s address is left exactly as it was, beside theirs and on its own',
    ($besideLonger['toRecipients'] ?? '') === 'xpat.erased@selftest.invalid, [erased]'
    && ($onlyLonger['toRecipients'] ?? '') === 'xpat.erased@selftest.invalid', json_encode([$besideLonger, $onlyLonger]));
$capitals = ge_row($logCapitals);
ge_ok('the person\'s address written with capitals, and with no space after the comma, is still found; the list keeps its shape',
    ($capitals['toRecipients'] ?? '') === '[erased],dee.control@selftest.invalid', json_encode($capitals));

// =============================================================================
ge_section('6', 'A step that fails: recorded, the rest still run, and a second run finishes');
// =============================================================================
$worldB = ge_buildWorld(P_B, 'bo.second@selftest.invalid', 'Bo Second');
ge_mailercloudStandIn();
ge_request(REQ_B, P_B, 'bo.second@selftest.invalid', 'Bo Second', 'processing', 'Bo asked by letter.');
$worldB['allowed'][ge_keyText('tblErasureRequest', ['requestID' => REQ_B])] = true;
$beforeRowsB = [];
foreach ($worldB['rows'] as $n => $tracked) {
    $beforeRowsB[$n] = ge_row($tracked['ref']);
}
$printsBeforeB = ge_snapshot();
$worldB['givingLines'] = ge_expectedGivingLines(P_B);

// One table's update is made to fail, the way a lock or a full disk would.
ge_trigger('selftest_gdpr_fail_step', "CREATE TRIGGER `selftest_gdpr_fail_step` BEFORE UPDATE ON `tblExternalFeedRuns` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: this update was made to fail'");
$resultB1 = ge_execute(REQ_B, P_B);
ge_ok('the run still ends without an exception, and reports exactly one failed step',
    // CHANGED by mail package M3: + 6 became + 7 (the mail queue's step), here and four lines down.
    // CHANGED by #707: + 7 became + 8 (the change-history step).
    // CHANGED by #1064 round 5: + 2 when the person has an earlier address.
    is_array($resultB1) === true && $resultB1['failed'] === 1
        && $resultB1['steps'] === $instructionCount + 12 + 2 * $worldB['earlier'],
    $resultB1 instanceof Throwable ? get_class($resultB1) . ': ' . $resultB1->getMessage() : json_encode($resultB1));
$reqB = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_B]);
ge_ok('the request is back at "pending review" with its account number, name, address and notes all still on it',
    $reqB !== null && $reqB['status'] === 'pending_review' && (int) $reqB['userID'] === P_B
    && $reqB['subjectEmail'] === 'bo.second@selftest.invalid' && $reqB['subjectName'] === 'Bo Second'
    && $reqB['notes'] === 'Bo asked by letter.' && $reqB['processedAt'] === null, json_encode($reqB));
$auditB1 = ge_audit(REQ_B);
$auditB1Problems = ge_checkAudit($worldB, $auditB1, true, ['tblExternalFeedRuns'], 'failed');
ge_ok('the audit trail has a line for EVERY instruction: one "failed", and nothing after it was skipped',
    $auditB1Problems === [], implode('; ', array_slice($auditB1Problems, 0, 8)));
$summary = $auditB1[count($auditB1) - 1] ?? ['details' => ''];
ge_ok('its last line says how many steps failed and that the request can be run again',
    str_contains((string) $summary['details'], '1 of ' . ($instructionCount + 12 + 2 * $worldB['earlier']) . ' steps failed')
    && str_contains((string) $summary['details'], 'back at pending review'), (string) $summary['details']);
$rowsB1 = ge_checkRows($worldB, $beforeRowsB, ['tblExternalFeedRuns.triggeredByID']);
ge_ok('the failed table\'s row is untouched, and every other instruction still did its work',
    $rowsB1['problems'] === [], implode('; ', array_slice($rowsB1['problems'], 0, 8)));

// Between the two runs a message to the person's address is logged. The
// account row is already emptied, so only the request still knows the address.
ge_dropTrigger('selftest_gdpr_fail_step');
$lateLog = ge_insert('tblEmailLog', [], ['toRecipients' => 'bo.second@selftest.invalid']);
$worldB['allowed'][ge_keyText('tblEmailLog', $lateLog['key'])] = true;
// Roll-out package A2b. After the FIRST run the account is already emptied
// ("[Deleted User]"), and the kept rows hold the only copy of the name.
$keptAfterB1 = ge_q('SELECT keptDonorID, siteID, fullName, address, postcode, lastGiftDate, createdAt FROM tblGivingKeptDonors WHERE donorID = ? AND erasureRequestID = ? ORDER BY keptDonorID', 'ii', [P_B, REQ_B]);
$accountB1   = ge_one('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [P_B]);
$worldB['givingLines'] = ge_expectedGivingLines(P_B);
$givingCountB2         = count($worldB['givingLines']);
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ? AND status = 'pending_review'", 'i', [REQ_B]);
$resultB2 = ge_execute(REQ_B, P_B);
$keptAfterB2 = ge_q('SELECT keptDonorID, siteID, fullName, address, postcode, lastGiftDate, createdAt FROM tblGivingKeptDonors WHERE donorID = ? AND erasureRequestID = ? ORDER BY keptDonorID', 'ii', [P_B, REQ_B]);
foreach ($keptAfterB2 as $keptRow) {
    $worldB['allowed'][ge_keyText('tblGivingKeptDonors', ['keptDonorID' => (int) $keptRow['keptDonorID']])] = true;
}
ge_ok('A SECOND RUN NEVER OVERWRITES THE KEPT NAME: the account already said "[Deleted User]" when it ran, and every kept row still holds the real name, unchanged, with no row added',
    $accountB1['fullName'] === GdprEraser::TOMBSTONE_NAME && count($keptAfterB1) >= 2 && $keptAfterB2 === $keptAfterB1
    && count(array_filter($keptAfterB2, static fn (array $r): bool => $r['fullName'] === 'Bo Second')) === count($keptAfterB2),
    json_encode([$accountB1, $keptAfterB1, $keptAfterB2]));
ge_ok('run again: no failed step',
    is_array($resultB2) === true && $resultB2['failed'] === 0,
    $resultB2 instanceof Throwable ? get_class($resultB2) . ': ' . $resultB2->getMessage() : json_encode($resultB2));
$reqB2 = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_B]);
ge_ok('the request is now "completed" and cleared',
    $reqB2 !== null && $reqB2['status'] === 'completed' && $reqB2['userID'] === null
    && $reqB2['subjectEmail'] === 'deleted-' . REQ_B . '@example.invalid', json_encode($reqB2));
$rowsB2 = ge_checkRows($worldB, $beforeRowsB);
ge_ok('every instruction has now done its work, the one that failed included', $rowsB2['problems'] === [],
    implode('; ', array_slice($rowsB2['problems'], 0, 8)));
// The second run finds almost nothing left to do. It must still write a line
// for every instruction - "nothing held" - or a step that never ran would
// look exactly like a step with nothing to do.
$auditB2   = array_slice(ge_audit(REQ_B), count($auditB1));
$noneLines = count(array_filter($auditB2, static fn (array $l): bool => $l['action'] === 'none'));
ge_ok('the second run also wrote one line per instruction, most of them "nothing held" (' . count($auditB2) . ' lines, ' . $noneLines . ' "none")',
    // CHANGED by roll-out package A2b: plus one "already dealt with" line
    // for each organisation that kept something on the first run.
    // (And one line for the counted envelopes, which is why "- 1" below.)
    // CHANGED by mail package M3: + 5 became + 6 (the mail queue's line).
    // CHANGED by #707: + 6 became + 7 (the change-history step's line).
    count($auditB2) === $instructionCount + 11 + $givingCountB2 && $givingCountB2 >= 3 && $noneLines > 100
    && ($auditB2[count($auditB2) - 1]['action'] ?? '') === 'completed'
    && count(array_filter($auditB2, static fn (array $l): bool => $l['tableName'] === 'GivingRecords'
        && str_contains((string) $l['details'], 'already dealt with by an earlier run')
        // 🔁 #941 check round 2: the line says "nothing was overwritten" now.
        && str_contains((string) $l['details'], 'nothing was overwritten'))) === $givingCountB2 - 1,
    // The expected count printed here said "+ 6" after #707 made the check
    // "+ 7", so a failure here printed a wrong expectation. It prints the
    // number the check really asks for, and the "not overwritten" count.
    count($auditB2) . ' lines, expected ' . ($instructionCount + 11 + $givingCountB2) . '; "already dealt with ... nothing was overwritten" lines: '
    . count(array_filter($auditB2, static fn (array $l): bool => $l['tableName'] === 'GivingRecords'
        && str_contains((string) $l['details'], 'nothing was overwritten'))) . ', expected ' . ($givingCountB2 - 1));
$lateNow = ge_row($lateLog);
ge_ok('the second run still found the person\'s address: the message logged between the runs is scrubbed',
    $lateNow !== null && $lateNow['toRecipients'] === '[erased]', json_encode($lateNow));
ge_ok('the audit trail of both runs together still verifies', GdprEraser::verifyAuditChain(REQ_B) === true);
$unexpectedB = ge_unexpectedChanges($printsBeforeB, ge_snapshot(), $worldB['allowed']);
ge_ok('across both runs, nothing that was not the person\'s own changed anywhere in the database',
    $unexpectedB === [], implode('; ', array_slice($unexpectedB, 0, 10)));

// =============================================================================
ge_section('7', 'If the audit trail cannot be written, the run stops and nothing is half-recorded');
// =============================================================================
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_C, 'Cy Third', 'cy.third@selftest.invalid');
$first    = GdprEraser::catalogue()[0];
$firstRef = ge_insert((string) $first['table'], [(string) $first['userCol'] => P_C]);
ge_ensureParents($firstRef);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_PC, P_C, 'cy.third@selftest.invalid', 'Cy Third', 'processing');
$firstWas = ge_row($firstRef);

ge_trigger('selftest_gdpr_fail_audit', "CREATE TRIGGER `selftest_gdpr_fail_audit` BEFORE INSERT ON `tblErasureAudit` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: the audit trail was made to fail'");
$resultC1 = ge_execute(REQ_PC, P_C);
ge_dropTrigger('selftest_gdpr_fail_audit');
ge_ok('the run stops with a plain message that says the request can be run again',
    $resultC1 instanceof RuntimeException && str_contains($resultC1->getMessage(), 'stopped before it finished')
    && str_contains($resultC1->getMessage(), 'back at pending review'),
    $resultC1 instanceof Throwable ? $resultC1->getMessage() : json_encode($resultC1));
$reqPc = ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_PC]);
ge_ok('the request is back at "pending review" with its account number still on it',
    $reqPc !== null && $reqPc['status'] === 'pending_review' && (int) $reqPc['userID'] === P_C, json_encode($reqPc));
ge_ok('the step whose audit line could not be written was undone: the row still names the person, and no audit line exists',
    ge_row($firstRef) === $firstWas && ge_audit(REQ_PC) === [], json_encode([ge_row($firstRef), count(ge_audit(REQ_PC))]));
$userC = ge_one('SELECT fullName, emailAddress FROM tblUsers WHERE userID = ?', 'i', [P_C]);
ge_ok('nothing later ran: the account row is not emptied', $userC !== null && $userC['fullName'] === 'Cy Third', json_encode($userC));
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_PC]);
// #1064 round 5: an address from before somebody else changed it (the made-up
// row fills every column) adds two lines after the send log's, read now,
// before the run empties it.
$cNow    = ge_one('SELECT earlierEmails AS e, emailAddress AS a FROM tblUsers WHERE userID = ?', 'i', [P_C]);
$offC    = 2 * count(array_diff(\Portal\Core\AccountMerge::addressList($cNow['e'] ?? null), [(string) ($cNow['a'] ?? '')]));
$resultC2 = ge_execute(REQ_PC, P_C);
$reqPc2   = ge_one('SELECT status, userID FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_PC]);
ge_ok('run again with the audit trail working: completed, and the first step is now recorded',
    // CHANGED by roll-out package A2b: the first line of a run is now the
    // giving-records step's ("no giving records are held" for this person),
    // and the first instruction's line is the second.
    is_array($resultC2) === true && $resultC2['failed'] === 0 && $reqPc2['status'] === 'completed'
    // (Then the counted-envelopes line, so the first instruction's is the third.)
    && (ge_audit(REQ_PC)[0]['tableName'] ?? '') === 'GivingRecords' && (ge_audit(REQ_PC)[0]['action'] ?? '') === 'none'
    && (ge_audit(REQ_PC)[1]['tableName'] ?? '') === 'CountEnvelopes' && (ge_audit(REQ_PC)[1]['action'] ?? '') === 'none'
    // CHANGED by mail package M3: then the two steps that find the person by
    // their e-mail address (the mail queue, then the send log), so the first
    // instruction's line is the fifth.
    // CHANGED by #707: then the change history ABOUT the person, which must
    // also run before the walk, so the first instruction's line is the sixth.
    && (ge_audit(REQ_PC)[2]['tableName'] ?? '') === 'tblMailQueue' && (ge_audit(REQ_PC)[2]['action'] ?? '') === 'none'
    && (ge_audit(REQ_PC)[3]['tableName'] ?? '') === 'tblEmailLog'
    && ($offC === 0 || ((ge_audit(REQ_PC)[4]['tableName'] ?? '') === 'tblMailQueue' && (ge_audit(REQ_PC)[3 + $offC]['tableName'] ?? '') === 'tblEmailLog'))
    // CHANGED by #1067: the remembered map positions come first, also before the
    // walk, then the change history, so the first instruction's line is the seventh.
    // CHANGED by the Mailercloud package: its list-contact line comes before the map positions,
    // so the first instruction's line is the eighth.
    && (ge_audit(REQ_PC)[4 + $offC]['tableName'] ?? '') === 'tblMailercloudMember'
    && (ge_audit(REQ_PC)[5 + $offC]['tableName'] ?? '') === 'tblGeocodeCache'
    // CHANGED by #1257 B4 (and the noticeboard originals step before it, which this list had not recorded):
    // those two lines come before the change history, so the first instruction's line is the tenth.
    && (ge_audit(REQ_PC)[6 + $offC]['tableName'] ?? '') === 'NoticeboardPictureOriginals'
    && (ge_audit(REQ_PC)[7 + $offC]['tableName'] ?? '') === 'NoticeboardSuggestions'
    && (ge_audit(REQ_PC)[8 + $offC]['tableName'] ?? '') === 'tblAuditTrail'
    && (ge_audit(REQ_PC)[9 + $offC]['tableName'] ?? '') === (string) $first['table']
    && in_array(ge_audit(REQ_PC)[9 + $offC]['action'] ?? '', ['anonymise', 'delete'], true),
    $resultC2 instanceof Throwable ? $resultC2->getMessage() : json_encode([$resultC2, $reqPc2, ge_audit(REQ_PC)[0] ?? null, ge_audit(REQ_PC)[4] ?? null]));

// =============================================================================
ge_section('7b', 'A file that cannot be deleted, and a send log that cannot be updated');
// =============================================================================
// Two steps that are not table instructions. Each used to be passed over when
// it failed: the statement with the person's name on it stayed on disk, or
// their address stayed in the send log, and the erasure was reported complete.
// One run for each, so each is shown on its own to stop the request closing.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_E, 'Eli Fifth', 'eli.fifth@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_E, P_E, 'eli.fifth@selftest.invalid', 'Eli Fifth', 'processing');
$dirE  = dirname($statementDir) . DIRECTORY_SEPARATOR . '2';
$fileE = $dirE . DIRECTORY_SEPARATOR . 'statement-' . P_E . '-2025.pdf';
mkdir($dirE, 0700);
file_put_contents($fileE, 'made-up statement');
$GLOBALS['ge_files'][] = $fileE;
$failedLines = static fn (int $requestId, int $from): array => array_values(array_filter(
    array_slice(ge_audit($requestId), $from),
    static fn (array $l): bool => $l['action'] === 'failed' && $l['tableName'] !== 'tblErasureRequest'
));
$isRoot = function_exists('posix_geteuid') === true && posix_geteuid() === 0;

// Run 1: the folder is read-only, so the file cannot be deleted.
chmod($dirE, 0500);
$resultE1 = ge_execute(REQ_E, P_E);
chmod($dirE, 0700);
$failedE1 = $failedLines(REQ_E, 0);
$reqE1    = ge_one('SELECT status, userID FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_E]);
ge_ok('a statement file that cannot be deleted is a failed step, recorded as one',
    is_array($resultE1) === true && $resultE1['failed'] === 1 && count($failedE1) === 1
    && $failedE1[0]['tableName'] === 'GivingStatementPdfFiles' && str_contains((string) $failedE1[0]['details'], 'still on disk'),
    ($isRoot === true ? 'THIS RUN IS ROOT, which a read-only folder cannot stop: run it as an ordinary user. ' : '')
    . ($resultE1 instanceof Throwable ? $resultE1->getMessage() : json_encode([$resultE1, $failedE1])));
ge_ok('...so the request is NOT closed, and the file is still there to be deleted next time',
    $reqE1['status'] === 'pending_review' && (int) $reqE1['userID'] === P_E && is_file($fileE) === true, json_encode($reqE1));

// Run 2: the file can now go, but the send log cannot be updated.
$logE = ge_insert('tblEmailLog', [], ['toRecipients' => 'eli.fifth@selftest.invalid']);
ge_trigger('selftest_gdpr_fail_log', "CREATE TRIGGER `selftest_gdpr_fail_log` BEFORE UPDATE ON `tblEmailLog` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: the send log was made to fail'");
$linesSoFar = count(ge_audit(REQ_E));
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_E]);
$resultE2 = ge_execute(REQ_E, P_E);
ge_dropTrigger('selftest_gdpr_fail_log');
$failedE2 = $failedLines(REQ_E, $linesSoFar);
$reqE2    = ge_one('SELECT status, userID FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_E]);
ge_ok('a send log that cannot be updated is a failed step, recorded as one',
    is_array($resultE2) === true && $resultE2['failed'] === 1 && count($failedE2) === 1 && $failedE2[0]['tableName'] === 'tblEmailLog',
    $resultE2 instanceof Throwable ? $resultE2->getMessage() : json_encode([$resultE2, $failedE2]));
ge_ok('...so the request is NOT closed, and the address is still in the send log to be removed next time',
    $reqE2['status'] === 'pending_review' && (int) $reqE2['userID'] === P_E
    && (ge_row($logE)['toRecipients'] ?? '') === 'eli.fifth@selftest.invalid' && is_file($fileE) === false,
    json_encode([$reqE2, ge_row($logE), is_file($fileE)]));

// Run 3: nothing in the way.
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_E]);
$resultE3 = ge_execute(REQ_E, P_E);
$reqE3    = ge_one('SELECT status, userID FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_E]);
ge_ok('with both put right, the next run completes: the file is gone and the address is out of the send log',
    is_array($resultE3) === true && $resultE3['failed'] === 0 && $reqE3['status'] === 'completed'
    && is_file($fileE) === false && (ge_row($logE)['toRecipients'] ?? '') === '[erased]',
    $resultE3 instanceof Throwable ? $resultE3->getMessage() : json_encode([$resultE3, $reqE3, ge_row($logE)]));
@rmdir($dirE);

// =============================================================================
ge_section('7c', 'A database that is missing a column, and one that is missing a table');
// =============================================================================
// The two look alike and must not be treated alike. A missing TABLE is an app
// that was never installed: nothing can be held there, so the step is skipped.
// A missing COLUMN is a table that exists and was never looked at: that is a
// failed step, and the request must not be closed as if it had been.
// (Both were once written down as "table-missing" and the request closed.)
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_F, 'Fen Sixth', 'fen.sixth@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_F, P_F, 'fen.sixth@selftest.invalid', 'Fen Sixth', 'processing');
$mysqli->query('ALTER TABLE `tblAssetAudit` DROP COLUMN `actorUserID`');
$mysqli->query('RENAME TABLE `tblUserTours` TO `selftest_hidden_user_tours`');
$resultF1 = ge_execute(REQ_F, P_F);
$mysqli->query('RENAME TABLE `selftest_hidden_user_tours` TO `tblUserTours`');
$mysqli->query('ALTER TABLE `tblAssetAudit` ADD COLUMN `actorUserID` INT DEFAULT NULL, ADD KEY `idx_astaud_actor` (`actorUserID`)');
$auditF1  = ge_audit(REQ_F);
$columnF  = array_values(array_filter($auditF1, static fn (array $l): bool => $l['tableName'] === 'tblAssetAudit'));
$tableF   = array_values(array_filter($auditF1, static fn (array $l): bool => $l['tableName'] === 'tblUserTours'));
$reqF1    = ge_one('SELECT status, userID, subjectEmail FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_F]);
ge_ok('a missing column is a failed step and the request is NOT closed: back at "pending review" with everything on it',
    is_array($resultF1) === true && $resultF1['failed'] === 1 && $reqF1['status'] === 'pending_review'
    && (int) $reqF1['userID'] === P_F && $reqF1['subjectEmail'] === 'fen.sixth@selftest.invalid',
    $resultF1 instanceof Throwable ? $resultF1->getMessage() : json_encode([$resultF1, $reqF1]));
ge_ok('the audit line names the column and does not call it a missing table; the missing TABLE is a skip, not a failure',
    count($columnF) === 1 && $columnF[0]['action'] === 'failed' && str_contains((string) $columnF[0]['details'], 'actorUserID')
    && str_contains((string) $columnF[0]['details'], 'table-missing') === false
    && count($tableF) === 1 && $tableF[0]['action'] === 'skip' && $tableF[0]['details'] === 'table-missing',
    json_encode([$columnF, $tableF]));
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_F]);
// This run is pressed by the person being erased (an administrator carrying
// out their own request), for the check after next.
$resultF2 = ge_execute(REQ_F, P_F, P_F);
$reqF2    = ge_one('SELECT status, processedByID, processedAt FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_F]);
ge_ok('once the column is back (the database upgraded), running the request again completes it',
    is_array($resultF2) === true && $resultF2['failed'] === 0 && $reqF2['status'] === 'completed',
    $resultF2 instanceof Throwable ? $resultF2->getMessage() : json_encode([$resultF2, $reqF2]));
ge_ok('an administrator who carries out their OWN erasure is not written onto the request as who did it (that would put their number straight back)',
    $reqF2['processedByID'] === null && $reqF2['processedAt'] !== null, json_encode($reqF2));

// =============================================================================
ge_section('7d', 'The person\'s photo: what is refused, and a file that cannot be deleted (roll-out package A2a)');
// =============================================================================
// A path kept in a database column must not be trusted with the right to
// delete files. Three things are refused, and each must leave the file where
// it is, leave the links on the account, and count as a FAILED step.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_G, 'Gil Seventh', 'gil.seventh@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_G, P_G, 'gil.seventh@selftest.invalid', 'Gil Seventh', 'processing');
$photoStep  = new ReflectionMethod(GdprEraser::class, 'eraseProfileImages');
$photoState = static fn (): array => ge_one('SELECT avatarPath, displayPhoto FROM tblUsers WHERE userID = ?', 'i', [P_G]);
$lastAudit  = static function (int $requestId): array {
    $lines = ge_audit($requestId);

    return $lines[count($lines) - 1] ?? ['action' => '', 'tableName' => '', 'details' => ''];
};

// 1. An image, but OUTSIDE the uploads folder, reached with "..".
$outside = ge_file('outside-the-uploads-folder.jpg');
ge_q("UPDATE tblUsers SET avatarPath = NULL, displayPhoto = '../outside-the-uploads-folder.jpg' WHERE userID = ?", 'i', [P_G]);
$outcomeOutside = $photoStep->invoke(null, REQ_G, P_G);
ge_ok('a photo path that climbs OUT of the uploads folder is refused: a failed step, the file untouched, the link left on the account',
    $outcomeOutside === 'failed' && is_file($outside) === true && $photoState()['displayPhoto'] === '../outside-the-uploads-folder.jpg'
    && $lastAudit(REQ_G)['action'] === 'failed' && $lastAudit(REQ_G)['tableName'] === 'ProfileImageFiles'
    && str_contains((string) $lastAudit(REQ_G)['details'], 'outside-the-uploads-folder') === false,
    json_encode([$outcomeOutside, is_file($outside), $photoState(), $lastAudit(REQ_G)]));

// 2. Inside the uploads folder, but NOT an image: another person's statement.
ge_q("UPDATE tblUsers SET displayPhoto = ? WHERE userID = ?", 'si', ['giving/statements/1/statement-' . C . '-2025.pdf', P_G]);
$outcomePdf = $photoStep->invoke(null, REQ_G, P_G);
ge_ok('a photo path that points at a file which is not an image (another person\'s giving statement) is refused, and that file is untouched',
    $outcomePdf === 'failed' && is_file($controlFile) === true && $photoState()['displayPhoto'] !== null
    && $lastAudit(REQ_G)['action'] === 'failed', json_encode([$outcomePdf, is_file($controlFile), $photoState()]));

// 2b. In the WEB folder. A photo address without "http" in front means a file
//     under the web folder (Portal\Core\Avatar). Nothing in the web folder is
//     ever deleted on the say-so of a column: that folder holds the portal's
//     own pages and pictures. A file found there is refused, so that a person
//     looks at it. (The web folder is wherever the web server says it is;
//     here it is a made-up one inside the scratch folder.)
$inWebFolder = ge_file('made-up-web-folder/uploads/avatars/' . P_G . '.jpg');
$_SERVER['DOCUMENT_ROOT'] = PORTAL_ROOT . DIRECTORY_SEPARATOR . 'made-up-web-folder';
ge_q("UPDATE tblUsers SET displayPhoto = NULL, avatarPath = ? WHERE userID = ?", 'si', ['uploads/avatars/' . P_G . '.jpg', P_G]);
$outcomeWeb = $photoStep->invoke(null, REQ_G, P_G);
unset($_SERVER['DOCUMENT_ROOT']);
ge_ok('a photo that is a file in the WEB folder is refused too: a failed step, the file untouched, the link left on the account',
    $outcomeWeb === 'failed' && is_file($inWebFolder) === true && $photoState()['avatarPath'] === 'uploads/avatars/' . P_G . '.jpg'
    && $lastAudit(REQ_G)['action'] === 'failed', json_encode([$outcomeWeb, is_file($inWebFolder), $photoState()]));
ge_q('UPDATE tblUsers SET avatarPath = NULL WHERE userID = ?', 'i', [P_G]);

// 3. A real photo that cannot be deleted (its folder is read-only). Through
//    the whole erasure this time, to show the request is NOT closed.
$lockedPhoto = ge_file('_uploads/directory-locked/' . P_G . '.png');
ge_q("UPDATE tblUsers SET displayPhoto = ? WHERE userID = ?", 'si', ['directory-locked/' . P_G . '.png', P_G]);
chmod(dirname($lockedPhoto), 0500);
$resultG1 = ge_execute(REQ_G, P_G);
chmod(dirname($lockedPhoto), 0700);
$reqG1    = ge_one('SELECT status, userID FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_G]);
$failedG1 = $failedLines(REQ_G, 3);
ge_ok('a photo file that cannot be deleted is a failed step: the request is NOT closed, the file is still there, and so is the link to it',
    is_array($resultG1) === true && $resultG1['failed'] === 1 && count($failedG1) === 1
    && $failedG1[0]['tableName'] === 'ProfileImageFiles' && str_contains((string) $failedG1[0]['details'], 'still on disk')
    && $reqG1['status'] === 'pending_review' && (int) $reqG1['userID'] === P_G && is_file($lockedPhoto) === true
    && $photoState()['displayPhoto'] === 'directory-locked/' . P_G . '.png',
    ($isRoot === true ? 'THIS RUN IS ROOT, which a read-only folder cannot stop: run it as an ordinary user. ' : '')
    . ($resultG1 instanceof Throwable ? $resultG1->getMessage() : json_encode([$resultG1, $failedG1, $reqG1, $photoState()])));

// 4. Nothing in the way: the next run finds the file again and finishes.
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_G]);
$resultG2 = ge_execute(REQ_G, P_G);
$reqG2    = ge_one('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_G]);
ge_ok('with the folder writable again the next run finds the file through the link it left, deletes it, empties the links and completes',
    is_array($resultG2) === true && $resultG2['failed'] === 0 && $reqG2['status'] === 'completed' && is_file($lockedPhoto) === false
    && $photoState()['displayPhoto'] === null && $photoState()['avatarPath'] === null && is_file($outside) === true,
    $resultG2 instanceof Throwable ? $resultG2->getMessage() : json_encode([$resultG2, $reqG2, $photoState()]));

// =============================================================================
ge_section('8', 'The guards themselves can fail');
// =============================================================================
// A check that can only ever say "yes" proves nothing, so two of them are
// shown saying "no".
$processEntry = new ReflectionMethod(GdprEraser::class, 'processEntry');
$controlRef   = null;
foreach (ge_q('SELECT * FROM tblEventAttendance WHERE userID = ?', 'i', [C]) as $row) {
    $controlRef = $row;
}
$outcome = $processEntry->invoke(null, $mysqli, REQ_PC, C, ['table' => 'tblEventAttendance', 'userCol' => 'userID', 'action' => 'tidy-up']);
$stillThere = ge_q('SELECT * FROM tblEventAttendance WHERE userID = ?', 'i', [C]);
$lastLine   = ge_audit(REQ_PC);
$lastLine   = $lastLine[count($lastLine) - 1];
ge_ok('an instruction nobody recognises is refused: a failed step, a line saying so, and the row untouched',
    $outcome === 'failed' && $controlRef !== null && ($stillThere[0] ?? null) === $controlRef
    && $lastLine['action'] === 'failed' && str_contains((string) $lastLine['details'], 'unrecognised instruction'),
    json_encode([$outcome, $lastLine]));
// The guard that stops an instruction wiping ANOTHER person's number. When an
// instruction lists a person column to empty beside the one it matches on,
// that column is emptied only where it names the erased person. No
// instruction lists one any more (each person column has an instruction of
// its own since 11 October 2026, and tools/gdpr-coverage-selftest.php fails
// if one comes back), so the made-up world no longer exercises this guard,
// and a planted fault that removed it went unnoticed. It is still the last
// thing standing between a careless instruction and somebody else's number,
// so it is tested here directly, with an instruction of exactly that shape.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$sharedTask = ge_insert('tblTasks', ['assignedToID' => C, 'createdByID' => D], ['parentTaskID' => null]);
ge_ensureParents($sharedTask);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$guardOutcome = $processEntry->invoke(null, $mysqli, REQ_PC, C, ['table' => 'tblTasks', 'userCol' => 'assignedToID', 'action' => 'anonymise',
    'nullCols' => ['createdByID'], 'reason' => 'selftest: an instruction that lists a second person column']);
$sharedNow = ge_row($sharedTask);
ge_ok('an instruction that lists a second person column empties it ONLY where it names the erased person: somebody else\'s number on the same row is left alone',
    $guardOutcome === 'changed' && $sharedNow !== null && $sharedNow['assignedToID'] === null && (int) $sharedNow['createdByID'] === D,
    json_encode([$guardOutcome, $sharedNow]));
ge_q("UPDATE tblErasureAudit SET details = 'edited afterwards' WHERE requestID = ? ORDER BY auditID LIMIT 1", 'i', [REQ_A]);
ge_ok('an audit line edited afterwards breaks the chain, and verifying says so', GdprEraser::verifyAuditChain(REQ_A) === false);

// =============================================================================
ge_section('9', 'A request stuck at "processing" can be put back; one still running cannot (roll-out package A2a)');
// =============================================================================
// A run killed by the web host leaves its request at "processing", and the
// erasure page only runs one that is at "pending review". Nothing could put
// it back. Now something can, but only when the request has shown no sign of
// a run for a quarter of an hour.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_S, 'Sol Stuck', 'sol.stuck@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_S_OLD, P_S, 'sol.stuck@selftest.invalid', 'Sol Stuck', 'processing');
ge_request(REQ_S_LIVE, C, 'cal.control@selftest.invalid', 'Cal Control', 'processing');
ge_request(REQ_S_NULL, D, 'dee.control@selftest.invalid', 'Dee Control', 'processing');
ge_request(REQ_S_DONE, null, 'deleted-' . REQ_S_DONE . '@example.invalid', '', 'completed');
$setClaimed = static function (int $requestId, ?int $minutesAgo): void {
    if ($minutesAgo === null) {
        ge_q('UPDATE tblErasureRequest SET claimedAt = NULL WHERE requestID = ?', 'i', [$requestId]);

        return;
    }
    ge_q('UPDATE tblErasureRequest SET claimedAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? MINUTE) WHERE requestID = ?', 'ii', [$minutesAgo, $requestId]);
};
$requestRow = static fn (int $requestId): ?array => ge_one('SELECT status, claimedAt, userID, siteID FROM tblErasureRequest WHERE requestID = ?', 'i', [$requestId]);
$putBack    = static function (int $requestId, int $siteId = 1): string {
    try {
        return GdprEraser::putBackStuckRequest($requestId, $siteId);
    } catch (Throwable $e) {
        return 'threw: ' . $e->getMessage();
    }
};

// THE SERVER'S CLOCK MUST NOT MATTER. The connection is told it is thirteen
// hours ahead of UTC, then eleven behind. Written with NOW() instead of
// UTC_TIMESTAMP(), the first would put back a request that showed life a
// minute ago, and the second would refuse one that has been dead for twenty.
$setClaimed(REQ_S_LIVE, 1);
$mysqli->query("SET time_zone = '+13:00'");
$liveAhead = $putBack(REQ_S_LIVE);
$mysqli->query("SET time_zone = '-11:00'");
$liveBehind = $putBack(REQ_S_LIVE);
$liveRow    = $requestRow(REQ_S_LIVE);
ge_ok('a request that showed a sign of a run ONE minute ago is refused, whatever zone the database server keeps its clock in',
    $liveAhead === 'still-going' && $liveBehind === 'still-going' && $liveRow['status'] === 'processing'
    && $liveRow['claimedAt'] !== null && ge_audit(REQ_S_LIVE) === [], json_encode([$liveAhead, $liveBehind, $liveRow]));

$setClaimed(REQ_S_OLD, 20);
$oldBehind = $putBack(REQ_S_OLD);
$mysqli->query("SET time_zone = 'SYSTEM'");
$oldRow   = $requestRow(REQ_S_OLD);
$oldAudit = ge_audit(REQ_S_OLD);
ge_ok('one with no sign of a run for TWENTY minutes is put back to "pending review", with one audit line saying so and nothing else changed',
    $oldBehind === 'put-back' && $oldRow['status'] === 'pending_review' && $oldRow['claimedAt'] === null && (int) $oldRow['userID'] === P_S
    && count($oldAudit) === 1 && $oldAudit[0]['action'] === 'put-back' && str_contains((string) $oldAudit[0]['details'], 'safe to repeat')
    && GdprEraser::verifyAuditChain(REQ_S_OLD) === true, json_encode([$oldBehind, $oldRow, $oldAudit]));

$setClaimed(REQ_S_NULL, null);
$wrongSite    = $putBack(REQ_S_NULL, SITE_2);
$afterWrong   = $requestRow(REQ_S_NULL);
$rightSite    = $putBack(REQ_S_NULL);
$finished     = $putBack(REQ_S_DONE);
$alreadyBack  = $putBack(REQ_S_OLD);
ge_ok('another organisation\'s request is "not found" and untouched; one stuck from before the moment was recorded is put back; a finished one, and one already back, are left alone',
    $wrongSite === 'not-found' && $afterWrong['status'] === 'processing'
    && $rightSite === 'put-back' && $requestRow(REQ_S_NULL)['status'] === 'pending_review'
    && $finished === 'not-processing' && $requestRow(REQ_S_DONE)['status'] === 'completed'
    && $alreadyBack === 'not-processing' && count(ge_audit(REQ_S_OLD)) === 1,
    json_encode([$wrongSite, $afterWrong, $rightSite, $finished, $alreadyBack]));

// The sign of life itself: refreshed when a minute has gone by, and not before.
$beat = new ReflectionMethod(GdprEraser::class, 'stillGoing');
$setClaimed(REQ_S_LIVE, 10);
$tooSoon   = $beat->invoke(null, $mysqli, REQ_S_LIVE, time() - 30);
$agoBefore = (int) ge_one('SELECT TIMESTAMPDIFF(SECOND, claimedAt, UTC_TIMESTAMP()) AS s FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_S_LIVE])['s'];
$refreshed = $beat->invoke(null, $mysqli, REQ_S_LIVE, time() - 61);
$agoAfter  = (int) ge_one('SELECT TIMESTAMPDIFF(SECOND, claimedAt, UTC_TIMESTAMP()) AS s FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_S_LIVE])['s'];
ge_ok('a run refreshes its sign of life once a minute has passed, in UTC, and not before',
    $agoBefore >= 590 && $agoAfter >= 0 && $agoAfter <= 30 && $refreshed >= time() - 2 && $tooSoon < time() - 20,
    json_encode([$agoBefore, $agoAfter]));

// And the point of it all: a request that was put back can be run.
ge_q("UPDATE tblErasureRequest SET status = 'processing', claimedAt = UTC_TIMESTAMP() WHERE requestID = ? AND status = 'pending_review'", 'i', [REQ_S_OLD]);
$resultS = ge_execute(REQ_S_OLD, P_S);
ge_ok('a request that was put back runs to completion, and its audit trail (the put-back line and the run) verifies',
    is_array($resultS) === true && $resultS['failed'] === 0 && $requestRow(REQ_S_OLD)['status'] === 'completed'
    && GdprEraser::verifyAuditChain(REQ_S_OLD) === true,
    $resultS instanceof Throwable ? $resultS->getMessage() : json_encode([$resultS, $requestRow(REQ_S_OLD)]));

// =============================================================================
ge_section('10', 'Filing a request, and an administrator confirming one on the person\'s behalf (roll-out package A2a)');
// =============================================================================
// Before an administrator can run a request, somebody has to have confirmed
// it is the person's. Three ways: the emailed link ("Request data erasure"),
// the typed phrase ("Delete my account"), or an administrator who has checked.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_T, 'Tam Tenth', 'tam.tenth@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
// No address to build a link from, so no email is attempted here: the request
// names no host, and this throwaway database has no portal address set (the
// install script seeds `site.url` empty). PortalAddress then gives nothing.
unset($_SERVER['HTTP_HOST']);
$fullRequest = static fn (int $requestId): ?array => ge_one('SELECT * FROM tblErasureRequest WHERE requestID = ?', 'i', [$requestId]);

$ordinary    = GdprEraser::fileRequest(1, P_T);
$ordinaryRow = $fullRequest($ordinary['requestID']);
ge_ok('"Request data erasure" files a request that WAITS: "pending confirmation", with a link token, and no moment of confirmation',
    $ordinary['confirmed'] === false && $ordinaryRow['status'] === 'pending_confirmation' && (int) $ordinaryRow['userID'] === P_T
    && preg_match('/^[0-9a-f]{64}$/', (string) $ordinaryRow['confirmToken']) === 1 && $ordinaryRow['confirmedAt'] === null
    && $ordinaryRow['subjectEmail'] === 'tam.tenth@selftest.invalid', json_encode([$ordinary, $ordinaryRow]));

$typed    = GdprEraser::fileRequest(1, P_T, true);
$typedRow = $fullRequest($typed['requestID']);
ge_ok('"Delete my account" files a request that is ALREADY CONFIRMED: straight to "pending review", the moment recorded, no link token and no email',
    $typed['confirmed'] === true && $typed['mailed'] === false && $typedRow['status'] === 'pending_review'
    && $typedRow['confirmToken'] === null && $typedRow['confirmedAt'] !== null && (int) $typedRow['userID'] === P_T
    && ge_audit($typed['requestID']) === [], json_encode([$typed, $typedRow]));

$confirm = static function (int $requestId, int $siteId): string {
    try {
        return GdprEraser::confirmOnBehalf($requestId, $siteId, ADMIN);
    } catch (Throwable $e) {
        return 'threw: ' . $e->getMessage();
    }
};
$otherOrganisation = $confirm($ordinary['requestID'], SITE_2);
$afterOther        = $fullRequest($ordinary['requestID']);
ge_ok('an administrator of ANOTHER organisation cannot confirm it: "not found", the request untouched, no audit line',
    $otherOrganisation === 'not-found' && $afterOther === $ordinaryRow && ge_audit($ordinary['requestID']) === [],
    json_encode([$otherOrganisation, $afterOther]));

$onBehalf     = $confirm($ordinary['requestID'], 1);
$confirmedRow = $fullRequest($ordinary['requestID']);
$behalfAudit  = ge_audit($ordinary['requestID']);
ge_ok('an administrator of ITS organisation can: it moves to "pending review", the emailed link stops working, and ONE audit line says who confirmed and that they state they checked the person\'s identity',
    $onBehalf === 'confirmed' && $confirmedRow['status'] === 'pending_review' && $confirmedRow['confirmedAt'] !== null
    && $confirmedRow['confirmToken'] === null && (int) $confirmedRow['userID'] === P_T
    && count($behalfAudit) === 1 && $behalfAudit[0]['action'] === 'confirmed-on-behalf'
    && str_contains((string) $behalfAudit[0]['details'], 'account #' . ADMIN)
    && str_contains((string) $behalfAudit[0]['details'], 'states that they checked the person\'s identity')
    && str_contains((string) $behalfAudit[0]['details'], 'Nothing has been erased by this')
    && GdprEraser::verifyAuditChain($ordinary['requestID']) === true,
    json_encode([$onBehalf, $confirmedRow, $behalfAudit]));

$again        = $confirm($ordinary['requestID'], 1);
$typedAgain   = $confirm($typed['requestID'], 1);
$finishedOne  = $confirm(REQ_S_DONE, 1);
ge_ok('only a request that is WAITING can be confirmed: a second press, a request already confirmed by the typed phrase, and a finished one are all left alone, with no new audit line',
    $again === 'not-waiting' && $typedAgain === 'not-waiting' && $finishedOne === 'not-waiting'
    && count(ge_audit($ordinary['requestID'])) === 1 && ge_audit($typed['requestID']) === []
    && $fullRequest($typed['requestID']) === $typedRow && $fullRequest(REQ_S_DONE)['status'] === 'completed',
    json_encode([$again, $typedAgain, $finishedOne]));

ge_q("UPDATE tblErasureRequest SET status = 'processing', claimedAt = UTC_TIMESTAMP() WHERE requestID = ? AND status = 'pending_review'", 'i', [$ordinary['requestID']]);
$resultT = ge_execute($ordinary['requestID'], P_T);
ge_ok('a request confirmed on the person\'s behalf then runs to completion; the other request from the same account is closed with it; and the trail (the confirmation line, then the run) verifies',
    is_array($resultT) === true && $resultT['failed'] === 0 && $fullRequest($ordinary['requestID'])['status'] === 'completed'
    && $fullRequest($typed['requestID'])['status'] === 'completed' && GdprEraser::verifyAuditChain($ordinary['requestID']) === true
    && (ge_audit($ordinary['requestID'])[0]['action'] ?? '') === 'confirmed-on-behalf',
    $resultT instanceof Throwable ? $resultT->getMessage() : json_encode([$resultT, $fullRequest($ordinary['requestID'])]));

// =============================================================================
ge_section('11', 'Giving records: what keeps the donor\'s name, with rows that really are linked (roll-out package A2b)');
// =============================================================================
// Two REAL organisations with different rules, and three donors. Every date
// is counted back from today, so this section cannot go stale.
//
//   organisation 3   only gifts with a tax declaration, receipt or statement
//                    keep the donor's name (the default rule)
//   organisation 4   every gift keeps it
//
//   Hana   gives at both. At 3 she has a tax declaration, three gifts (one
//          from before the declaration), a statement the organisation issued,
//          and a statement she downloaded for herself.
//   Ian    gives at 3, with no declaration and no statement.
//   Kay    is never erased. Everything of hers must come through untouched.
/**
 * The moment this test takes as "now", in UTC.
 *
 * ONE reader, on purpose. Everything below that needs "today" starts from
 * it, so a COPY of this file can be run "at another hour of the day" by
 * moving this one line together with the clock reader in
 * GivingRetention::today(). Never moved in the checkout itself.
 */
function ge_now(): DateTimeImmutable
{
    return new DateTimeImmutable('now', new DateTimeZone('UTC'));
}

// "TODAY", for everything about WHEN a kept name is cleared, is the date
// TWELVE HOURS BEHIND UTC: the last place on Earth to reach a date, which is
// what the clearing asks since #604, for every organisation alike. Worked out
// here by taking twelve hours off UTC, not by the code under test and not
// through a zone's rules. (See "WHAT IT CANNOT PROVE" at the top for what
// this used to be.) The run takes under a minute and this is read once, so a
// run begun in the last minutes before 12:00 UTC is refused, not left to fail
// half way through when that date moves on.
if (ge_now()->format('H:i') >= '11:55' && ge_now()->format('H:i') < '12:00') {
    echo "REFUSED — it is within five minutes of 12:00 UTC, when the date at the last place on Earth changes; the giving sections read it once. Run this again after 12:00 UTC. Nothing more was checked.\n";
    exit(1);
}
$todayG1 = ge_now()->modify('-12 hours')->format('Y-m-d');
$ago = static fn (int $days): string => (new DateTimeImmutable($todayG1, new DateTimeZone('UTC')))->modify('-' . $days . ' days')->format('Y-m-d');

/** Write one organisation's own value of a setting, as the settings page does. */
function ge_setting(int $siteId, string $key, string $value): void
{
    ge_q(
        'INSERT INTO tblSettings (siteID, settingKey, settingValue, defaultValue, isSensitive) VALUES (?, ?, ?, ?, 0) '
        . 'ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue)',
        'isss',
        [$siteId, $key, $value, $value]
    );
}

/** A gift with real links: a real organisation, a real category, a real donor. */
function ge_gift(int $siteId, int $donor, string $date, int $pence, int $categoryId): array
{
    return ge_insert('tblGivingEntry', ['donorID' => $donor, 'recordedByID' => ADMIN], [
        'siteID' => $siteId, 'donatedAt' => $date, 'amountPence' => $pence, 'categoryID' => $categoryId, 'method' => 'bank-transfer',
        'donorName' => null, 'pledgeID' => null, 'campaignID' => null, 'currency' => 'GBP',
    ]);
}

/** A tax declaration that covers every date from `$from` on. */
function ge_declaration(int $siteId, int $donor, string $from, string $address, string $postcode): array
{
    return ge_insert('tblGiftAidDeclaration', ['donorID' => $donor], [
        'siteID' => $siteId, 'status' => 'active', 'validFrom' => $from, 'validTo' => null, 'address' => $address, 'postcode' => $postcode,
    ]);
}

/** A statement the organisation issued: its record, and the PDF on disk. */
function ge_statement(int $siteId, int $donor, string $from, string $to, string $mailedTo): array
{
    $file = ge_file('_uploads/giving/statements/' . $siteId . '/statement-' . $donor . '-' . $from . '_' . $to . '.pdf', 'made-up statement for ' . $donor);
    $ref  = ge_insert('tblGivingStatementLog', ['donorID' => $donor, 'createdByID' => ADMIN], [
        'siteID' => $siteId, 'periodKey' => $from . '_' . $to, 'fromDate' => $from, 'toDate' => $to, 'pdfPath' => $file, 'emailedTo' => $mailedTo,
        'errorMsg' => null,
    ]);

    return ['ref' => $ref, 'file' => $file];
}

$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_G1, 'timezone' => 'Europe/London']);
ge_insert('tblSites', [], ['siteID' => SITE_G2, 'timezone' => 'Pacific/Auckland']);
$catG1 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_G1]));
$catG2 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_G2]));
ge_user(P_H, 'Hana Kept', 'hana.kept@selftest.invalid');
ge_user(P_I, 'Ian Unkept', 'ian.unkept@selftest.invalid');
ge_user(P_K, 'Kay Control', 'kay.control@selftest.invalid');
ge_q("UPDATE tblUsers SET displayAddress = '3 Account Road, Keptown' WHERE userID = ?", 'i', [P_H]);

$h = [];
$h['declaration'] = ge_declaration(SITE_G1, P_H, $ago(400), '12 Kept Lane, Keptown', 'KT1 2AB');
$h['giftBefore']  = ge_gift(SITE_G1, P_H, $ago(500), 1000, $catG1);   // before the declaration, and in no statement
$h['giftOne']     = ge_gift(SITE_G1, P_H, $ago(300), 2500, $catG1);   // inside the declaration, and in the statement
$h['giftTwo']     = ge_gift(SITE_G1, P_H, $ago(100), 4000, $catG1);   // inside the declaration: the LAST kept gift
$issuedH          = ge_statement(SITE_G1, P_H, $ago(330), $ago(250), 'hana.kept@selftest.invalid');
$h['statement']   = $issuedH['ref'];
// A statement Hana made for herself from "my statement": a file, and no
// statement record behind it.
$ownFileH         = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(700) . '_' . $ago(600) . '.pdf', 'made-up statement');
// Two more she made for herself. One lists only a gift that is kept (the
// one of 100 days ago, inside the declaration): a copy that could not be made
// again. The other lists a kept gift AND the gift from before the declaration.
$ownAllKeptH      = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(120) . '_' . $ago(90) . '.pdf', 'made-up statement, all kept');
// 🧹 AND A PART-WRITTEN ONE, in the world where the donor's giving records are
//    KEPT. This is the branch #721's first version could not reach, and an
//    independent check is what found it: the widened glob FOUND the stray file
//    and `statementFileIsKept()` then KEPT it — under "every gift" it answers
//    kept for anything, and under "receipted gifts only" the `-4` chop for
//    `.pdf` left the period as `…-12-31.pdf.part-a1b2c3d4`, which does not
//    parse, so the "a name that gives no period is KEPT" fallback applied to a
//    file that is not a statement at all. The step then COUNTED it and told the
//    administrator it was tax evidence.
//
//    THE WORLD AROUND SECTION 4 COULD NOT REACH THIS: it never writes a
//    kept-donor row for the erased person, so the whole kept branch was dead —
//    and the proof is inside that test, whose own fixture period (`2025`) does
//    not parse either, so if the branch had run its "the person's file is
//    deleted" check would already have failed. It passed. This world is the one
//    that really has kept records, so the branch is live here.
$ownPartH         = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(120) . '_' . $ago(90) . '.pdf' . Pdf::PART_MARK . 'a1b2c3d4e5f6', 'half a made-up statement');
$ownMixedH        = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(510) . '_' . $ago(290) . '.pdf', 'made-up statement, mixed');
// 🧾 #703 round 11: a statement file whose NAME GIVES NO PERIOD. The statement
//    record's reason (the written list) and Delete my account say both halves -
//    KEPT at an organisation keeping the donor's name (keeping is the mistake
//    that can be put right), DELETED at one keeping nothing; the account summary
//    says the first (round 12 made it say "at an organisation keeping your
//    name"). Reversing statementFileIsKept()'s fallback failed nothing until this.
$noPeriodH        = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-copy.pdf', 'made-up statement, period not in its name');
// 📅 #891/#892: two statement files whose period names a day that DOES NOT
//    EXIST (a file written before the statement pages checked their dates
//    could). statementFileIsKept() used to count the gifts on such a file with
//    `donatedAt BETWEEN ? AND ?`, and BETWEEN answers an impossible end
//    differently by engine: none of Hana's gifts on MySQL 8.0/8.4, some on
//    MySQL 9.7 and MariaDB (measured). The ordinary rule must hold on every
//    engine: DELETED when a gift that lost her name (or no gift) is in range,
//    KEPT when only kept gifts are.
//      $badPeriodH     from the day of her gift of 500 days ago (which LOST her
//                      name: it is before her declaration) to an impossible
//                      day after her gift of 300 days ago -> DELETED, as
//                      $ownMixedH is. (Round 2 of the check found a first
//                      version KEEPING this, and a check here asserting it.)
//      $badAllKeptH    from an impossible day before her gift of 100 days ago
//                      (kept) to 90 days ago -> KEPT, as $ownAllKeptH is. This
//                      is the case BETWEEN got wrong: on 8.0/8.4 it found no
//                      gift and the file was deleted. With BETWEEN put back the
//                      check naming $badAllKeptH goes red on 8.0.36.
//    Both periods are BUILT FROM THE GIFTS' OWN DAYS, so they hold the right
//    gifts whatever day this runs (a fixed year did not: from about January
//    to May it missed the gift it was written around). The impossible day is
//    the 31st of the nearest month that has no 31st: never more than two
//    months away, so it stays clear of every other gift of hers here.
$thirtyFirstNoMonthHas = static function (string $ymd, int $step): string {
    // The 31st of the first month, from $ymd's (step +1, including it) or
    // before it (step -1, never including it), that has fewer than 31 days.
    $month = new DateTimeImmutable(substr($ymd, 0, 7) . '-01', new DateTimeZone('UTC'));
    if ($step < 0) {
        $month = $month->modify('-1 month');
    }
    while ((int) $month->format('t') === 31) {
        $month = $month->modify(($step < 0 ? '-' : '+') . '1 month');
    }

    return $month->format('Y-m') . '-31';
};
$badPeriodH       = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(500) . '_' . $thirtyFirstNoMonthHas($ago(300), 1) . '.pdf', 'made-up statement, impossible end, an unkept gift on it');
$badAllKeptH      = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $thirtyFirstNoMonthHas($ago(100), -1) . '_' . $ago(90) . '.pdf', 'made-up statement, impossible start, only a kept gift on it');
// 📏 #892 round 4: the two ENDS of a period are part of it. statementFileIsKept()
//    counts gifts with `>= ?` and `<= ?`, and nothing failed when either became
//    `>` or `<` -- yet with `<`, a statement whose only kept gift is on its LAST
//    day counts no gift and is DELETED, a copy that could not be made again.
//      $endDayKeptH    her kept gift of 100 days ago is the period's LAST day   -> KEPT
//      $startDayKeptH  the same gift is the period's FIRST day                  -> KEPT
//      $startUnkeptH   her UNKEPT gift of 500 days ago is the FIRST day, her
//                      kept gift of 300 days ago the last                       -> DELETED
//    The third pins the other half of the rule, the text comparison of the
//    gifts that lost her name (`$date >= $from`): with `>` it would miss the
//    unkept gift on the first day and KEEP the file.
//      $endUnkeptH     her kept gift of 100 days ago is the FIRST day, and a gift
//                      of 45 days ago that LOST her name is the LAST day     -> DELETED
//    That pins `$date <= $to`: with `<` it would miss the unkept gift on the
//    last day and KEEP the file. It needs an unkept gift LATER than a kept
//    one, which her world did not have (her declaration ran on for ever), so
//    her declaration now ends 60 days ago and one gift of hers is given 45
//    days ago, after it. Everything else of hers is older than 60 days, so no
//    other fixture changes what it holds. (The declaration's end is read by
//    GivingRetention::keptWhenSql() and by nothing this file asserts about.)
$endDayKeptH      = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(110) . '_' . $ago(100) . '.pdf', 'made-up statement, kept gift on its last day');
$startDayKeptH    = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(100) . '_' . $ago(95) . '.pdf', 'made-up statement, kept gift on its first day');
$startUnkeptH     = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(500) . '_' . $ago(300) . '.pdf', 'made-up statement, unkept gift on its first day');
ge_q('UPDATE tblGiftAidDeclaration SET validTo = ? WHERE siteID = ? AND donorID = ?', 'sii', [$ago(60), SITE_G1, P_H]);
$hGiftAfterDeclaration = ge_gift(SITE_G1, P_H, $ago(45), 900, $catG1);   // after her declaration ended: LOSES her name
$endUnkeptH       = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_H . '-' . $ago(100) . '_' . $ago(45) . '.pdf', 'made-up statement, unkept gift on its last day');
$h['envelope']    = ge_linked('tblCountEnvelopes', ['giverID' => P_H], ['giverName' => null, 'amount' => '12.50']);
$h['giftAllOne']  = ge_gift(SITE_G2, P_H, $ago(900), 700, $catG2);
$h['giftAllTwo']  = ge_gift(SITE_G2, P_H, $ago(50), 800, $catG2);
$fileAllH         = ge_file('_uploads/giving/statements/' . SITE_G2 . '/statement-' . P_H . '-' . $ago(60) . '_' . $ago(40) . '.pdf', 'made-up statement');

$i = [];
$i['giftOne'] = ge_gift(SITE_G1, P_I, $ago(200), 1500, $catG1);
$i['giftTwo'] = ge_gift(SITE_G1, P_I, $ago(20), 1600, $catG1);
$ownFileI     = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_I . '-' . $ago(365) . '_' . $ago(1) . '.pdf', 'made-up statement');
$noPeriodI    = ge_file('_uploads/giving/statements/' . SITE_G1 . '/statement-' . P_I . '-copy.pdf', 'made-up statement, period not in its name');

$k = [];
$k['declaration'] = ge_declaration(SITE_G1, P_K, $ago(400), '9 Control Close', 'CT9 9ZZ');
$k['gift']        = ge_gift(SITE_G1, P_K, $ago(90), 5000, $catG1);
$issuedK          = ge_statement(SITE_G1, P_K, $ago(330), $ago(250), 'kay.control@selftest.invalid');
$k['statement']   = $issuedK['ref'];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

ge_setting(SITE_G2, GivingRetention::KEY_SCOPE, GivingRetention::SCOPE_ALL);
ge_request(REQ_H, P_H, 'hana.kept@selftest.invalid', 'Hana Kept', 'processing');
ge_request(REQ_I, P_I, 'ian.unkept@selftest.invalid', 'Ian Unkept', 'processing');
ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID IN (?, ?)', 'iii', [SITE_G1, REQ_H, REQ_I]);

$hWas = array_map('ge_row', $h);
$iWas = array_map('ge_row', $i);
$kWas = array_map('ge_row', $k);
$printsBeforeH = ge_snapshot();
$settingsOfG1  = ge_q("SELECT settingKey, settingValue FROM tblSettings WHERE siteID = ? AND settingKey LIKE 'giving.retention.%'", 'i', [SITE_G1]);
ge_ok('the linked giving rows were built, and organisation 3 has set nothing yet: no country, no year end, nothing confirmed',
    in_array(null, $hWas, true) === false && in_array(null, $iWas, true) === false && in_array(null, $kWas, true) === false
    && $settingsOfG1 === [] && is_file($issuedH['file']) === true && is_file($ownFileH) === true && is_file($fileAllH) === true
    && is_file($ownFileI) === true && is_file($issuedK['file']) === true
    // #703 round 12: both no-period files really exist BEFORE the runs, so
    // "deleted" afterwards means the run deleted them.
    && is_file($noPeriodH) === true && is_file($noPeriodI) === true && is_file($badPeriodH) === true && is_file($badAllKeptH) === true
    && is_file($endDayKeptH) === true && is_file($startDayKeptH) === true && is_file($startUnkeptH) === true && is_file($endUnkeptH) === true
    && GivingRetention::ruleForSite(SITE_G1)['confirmed'] === false && GivingRetention::ruleForSite(SITE_G2)['scope'] === GivingRetention::SCOPE_ALL);

$resultH = ge_execute(REQ_H, P_H);
$hNow    = array_map('ge_row', $h);
$auditH  = ge_audit(REQ_H);
ge_ok('the erasure of a donor WITH a tax declaration ends with no failed step, and the request is completed',
    is_array($resultH) === true && $resultH['failed'] === 0
    && (ge_one('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_H])['status'] ?? '') === 'completed',
    $resultH instanceof Throwable ? $resultH->getMessage() : json_encode($resultH));

$accountH = ge_one('SELECT fullName, displayAddress, isActive FROM tblUsers WHERE userID = ?', 'i', [P_H]);
$keptG1   = ge_one('SELECT * FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_G1, P_H]);
ge_ok('THE NAME IS REALLY KEPT: the account is emptied, and the kept row holds the donor\'s full name, the home address and postcode from '
    . 'their declaration, the last kept gift\'s date, how many gifts are kept, and which request made it',
    $accountH['fullName'] === GdprEraser::TOMBSTONE_NAME && $accountH['displayAddress'] === null && (int) $accountH['isActive'] === 0
    && $keptG1 !== null && $keptG1['fullName'] === 'Hana Kept' && $keptG1['address'] === '12 Kept Lane, Keptown'
    && $keptG1['postcode'] === 'KT1 2AB' && $keptG1['scope'] === 'receipted' && $keptG1['lastGiftDate'] === $ago(100)
    && (int) $keptG1['keptGiftCount'] === 2 && (int) $keptG1['erasureRequestID'] === REQ_H && $keptG1['clearedAt'] === null
    && $keptG1['createdAt'] !== null, json_encode([$accountH, $keptG1]));
ge_ok('THE DECLARATION KEEPS THE FULL ADDRESS: not one column of it changed, and it still points at the donor\'s account',
    $hNow['declaration'] === $hWas['declaration'] && $hNow['declaration']['address'] === '12 Kept Lane, Keptown'
    && $hNow['declaration']['postcode'] === 'KT1 2AB' && (int) $hNow['declaration']['donorID'] === P_H, json_encode($hNow['declaration']));
$claimed = ge_q(
    'SELECT e.entryID, d.declarationID, k.fullName FROM tblGivingEntry e '
    . 'JOIN tblGiftAidDeclaration d ON d.siteID = e.siteID AND d.donorID = e.donorID AND d.validFrom <= e.donatedAt AND (d.validTo IS NULL OR d.validTo >= e.donatedAt) '
    . 'JOIN tblGivingKeptDonors k ON k.siteID = e.siteID AND k.donorID = e.donorID WHERE e.entryID IN (?, ?, ?) ORDER BY e.entryID',
    'iii',
    [ge_id($h['giftBefore']), ge_id($h['giftOne']), ge_id($h['giftTwo'])]
);
ge_ok('EACH CLAIMED GIFT STILL LINKS TO THE DECLARATION AND TO THE KEPT NAME: the two gifts the declaration covers are unchanged, still carry the donor\'s account number, and lead to the declaration and the name',
    $hNow['giftOne'] === $hWas['giftOne'] && $hNow['giftTwo'] === $hWas['giftTwo'] && (int) $hNow['giftOne']['donorID'] === P_H
    && (int) $hNow['giftTwo']['donorID'] === P_H && count($claimed) === 2
    && array_map('intval', array_column($claimed, 'entryID')) === [ge_id($h['giftOne']), ge_id($h['giftTwo'])]
    && array_unique(array_column($claimed, 'fullName')) === ['Hana Kept']
    && array_map('intval', array_unique(array_column($claimed, 'declarationID'))) === [ge_id($h['declaration'])],
    json_encode([$hNow['giftOne'], $hNow['giftTwo'], $claimed]));

// The tax claim file an organisation sends in, for a period that covers
// every gift here. It read the donor's name from the account, which now says
// "[Deleted User]".
$claimRows = array_map(static fn (string $line): array => str_getcsv($line, ',', '"', ''), array_filter(explode("\n", Giving::buildHmrcCsv(SITE_G1, $ago(800), $todayG1))));
$claimOfH  = array_values(array_filter($claimRows, static fn (array $r): bool => ($r[3] ?? '') === '12 Kept Lane'));
$claimText = json_encode($claimRows);
ge_ok('THE TAX CLAIM FILE still names the erased donor on both claimed gifts, with the house and postcode from the declaration, and has no "[Deleted User]" in it',
    count($claimOfH) === 2 && $claimOfH[0][1] === 'Hana' && $claimOfH[0][2] === 'Kept' && $claimOfH[0][4] === 'KT1 2AB'
    && array_column($claimOfH, 8) === ['25.00', '40.00'] && str_contains($claimText, 'Deleted') === false
    && count(array_filter($claimRows, static fn (array $r): bool => ($r[1] ?? '') === 'Kay')) === 1, $claimText);

ge_ok('a gift from BEFORE the declaration, in no statement, keeps its amount, date and method and loses the donor at once',
    ge_same($hWas['giftBefore'], $hNow['giftBefore'], ['donorID', 'donorName']) === true && $hNow['giftBefore']['donorID'] === null
    && $hNow['giftBefore']['donorName'] === null && (int) $hNow['giftBefore']['amountPence'] === 1000
    && $hNow['giftBefore']['donatedAt'] === $ago(500) && $hNow['giftBefore']['method'] === 'bank-transfer', json_encode($hNow['giftBefore']));

$fileLine = array_values(array_filter($auditH, static fn (array $l): bool => $l['tableName'] === 'GivingStatementPdfFiles'));
ge_ok('THE STATEMENT FILE IS STILL THERE: the statement the organisation issued is kept on disk and its record still points at it; only the address it was mailed to is emptied',
    is_file($issuedH['file']) === true && file_get_contents($issuedH['file']) === 'made-up statement for ' . P_H
    && ge_same($hWas['statement'], $hNow['statement'], ['emailedTo']) === true && $hNow['statement']['emailedTo'] === null
    && $hNow['statement']['pdfPath'] === $issuedH['file'] && (int) $hNow['statement']['donorID'] === P_H, json_encode($hNow['statement']));
// CHANGED after the independent check of 12 October 2026: a statement the
// donor made for themselves used to be deleted always. It is kept when every
// gift on it is a kept gift.
ge_ok('A STATEMENT THE DONOR MADE FOR THEMSELVES IS KEPT when every gift on it is a kept gift, and deleted when it lists a gift that lost the donor\'s name, or no gift at all; and the line says how many files were kept and how many deleted',
    is_file($ownAllKeptH) === true && file_get_contents($ownAllKeptH) === 'made-up statement, all kept'
    && is_file($ownMixedH) === false && is_file($ownFileH) === false
    // Deleted: 3, then 4 since #891/#892 ($badPeriodH), 5 since its round 4 ($startUnkeptH),
    // 6 since $endUnkeptH.
    && count($fileLine) === 1 && $fileLine[0]['action'] === 'delete' && $fileLine[0]['recordKey'] === '6 file(s)'
    // 4 since #703 round 11, which added a kept file whose name gives no period ($noPeriodH);
    // 5 since #891/#892, which added a kept one whose period has an impossible START ($badAllKeptH);
    // 7 since its round 4 ($endDayKeptH and $startDayKeptH).
    && str_contains((string) $fileLine[0]['details'], '7 rendered statement PDF(s) kept with the donor\'s giving records as tax evidence'),
    json_encode([is_file($ownAllKeptH), is_file($ownMixedH), is_file($ownFileH), $fileLine]));
// 🧹 THE DECISIVE #721 CHECK, and it is decisive because the KEPT branch is
//    live in this world. A half-written statement is a write that never
//    finished: it is evidence of nothing, so it must be DELETED even where
//    every real statement beside it is kept as tax evidence — and the kept
//    COUNT must not grow to include it, because that number is what an
//    administrator reads as "we kept this much".
//
//    Planting the old `statementFileIsKept()` back (no `PART_MARK` test) fails
//    this, and the plant reported it as tax evidence.
ge_ok('A PART-WRITTEN statement is DELETED even where the donor\'s records are kept, and is never counted as tax evidence (#721)',
    is_file($ownPartH) === false
    // The honest count is 7 since #891/#892 round 4 ($noPeriodH, $badAllKeptH,
    // $endDayKeptH and $startDayKeptH are among the kept); a part file wrongly
    // counted would make it 8. (It read 4, and forbade 5, from #703 round 11;
    // then 5, forbidding 6, until round 4.)
    && str_contains((string) $fileLine[0]['details'], '8 rendered statement PDF(s) kept') === false,
    json_encode(['part file still there' => is_file($ownPartH), 'line' => $fileLine]));

$keptG2 = ge_one('SELECT * FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_G2, P_H]);
ge_ok('AT THE ORGANISATION THAT KEEPS EVERY GIFT: both gifts keep the donor with no declaration at all, the kept row takes the address from the account, and the statement file there is kept',
    $hNow['giftAllOne'] === $hWas['giftAllOne'] && $hNow['giftAllTwo'] === $hWas['giftAllTwo'] && (int) $hNow['giftAllOne']['donorID'] === P_H
    && $keptG2 !== null && $keptG2['scope'] === 'all' && (int) $keptG2['keptGiftCount'] === 2 && $keptG2['fullName'] === 'Hana Kept'
    && $keptG2['address'] === '3 Account Road, Keptown' && $keptG2['postcode'] === null && $keptG2['lastGiftDate'] === $ago(50)
    && is_file($fileAllH) === true, json_encode([$keptG2, is_file($fileAllH)]));
ge_ok('a counted envelope loses its giver at once and keeps its amount',
    ge_same($hWas['envelope'], $hNow['envelope'], ['giverID', 'giverName']) === true && $hNow['envelope']['giverID'] === null
    && $hNow['envelope']['amount'] === $hWas['envelope']['amount'], json_encode($hNow['envelope']));

$lineG1 = array_values(array_filter($auditH, static fn (array $l): bool => $l['tableName'] === 'GivingRecords' && $l['recordKey'] === 'organisation #' . SITE_G1));
$lineG2 = array_values(array_filter($auditH, static fn (array $l): bool => $l['tableName'] === 'GivingRecords' && $l['recordKey'] === 'organisation #' . SITE_G2));
$textG1 = (string) ($lineG1[0]['details'] ?? '');
// The date the report must give, worked out HERE and not by the code under
// test: no year end is set, so one year after the last kept gift, plus the
// placeholder's years. (It used to be asked of GivingRetention::keepUntil()
// itself, and a planted fault that made that function a year short then
// passed this whole file, because the expectation moved with the fault.)
$untilG1 = (new DateTimeImmutable($ago(100), new DateTimeZone('UTC')))
    ->modify('+' . (1 + GivingRetention::data()['placeholderYears']) . ' years')->format('Y-m-d');
// "2 other gifts" since #892's last-day fixture: her gift of 500 days ago and the
// one given 45 days ago, after her declaration ended. (It read "1 other gift".)
ge_ok('THE REPORT says what is kept and until when, in words: 2 gifts, 1 tax declaration and 1 giving statement; 2 other gifts that no longer name the donor; and how the date was worked out',
    count($lineG1) === 1 && $lineG1[0]['action'] === 'retain'
    && str_contains($textG1, '2 gifts, 1 tax declaration and 1 giving statement keep the donor\'s details on this record until ' . GivingRetention::dateInWords($untilG1))
    && str_contains($textG1, '2 other gifts keep the amount, date and method and no longer name the donor')
    && str_contains($textG1, 'only on gifts covered by a tax declaration or a giving statement')
    && str_contains($textG1, 'last such gift ' . GivingRetention::dateInWords($ago(100)))
    && str_contains($textG1, 'no financial year end is set, so one year after that was used'), $textG1);
ge_ok('...and it says the period is NOT YET CONFIRMED and is a cautious placeholder, because the organisation has not said which country it is in; it never says the figure is what the law requires',
    str_contains($textG1, 'cautious placeholder, not a finding: this organisation has not said which country it is in')
    && str_contains($textG1, 'HAS NOT YET CONFIRMED IT, so nothing will be cleared until it does')
    && preg_match('/the law requires|required by law|legally required/i', $textG1) !== 1
    && count($lineG2) === 1 && str_contains((string) $lineG2[0]['details'], 'keeps the donor\'s name on every gift')
    && str_contains((string) $lineG2[0]['details'], 'No other gift of theirs is held there'), $textG1 . ' | ' . ($lineG2[0]['details'] ?? ''));
$named = array_values(array_filter($auditH, static fn (array $l): bool => preg_match('/Hana|Kept Lane|Account Road|KT1 2AB|hana\.kept/i', (string) $l['details'] . (string) $l['recordKey']) === 1));
ge_ok('NO LINE of the audit trail holds the donor\'s name, address, postcode or email address (' . count($auditH) . ' lines read), and the chain verifies',
    $named === [] && count($auditH) > 100 && GdprEraser::verifyAuditChain(REQ_H) === true, json_encode(array_slice($named, 0, 3)));

// Nothing else in the whole database changed: the rows named here are the
// only ones allowed to. The kept gifts and the declaration are NOT on the
// list, so this also holds each of them to "unchanged, byte for byte".
$allowedH = [ge_keyText('tblUsers', ['userID' => P_H]) => true, ge_keyText('tblErasureRequest', ['requestID' => REQ_H]) => true];
foreach (['giftBefore', 'statement', 'envelope'] as $name) {
    $allowedH[ge_keyText($h[$name]['table'], $h[$name]['key'])] = true;
}
// The gift given after her declaration ended loses her name too (#892's last-day fixture).
$allowedH[ge_keyText($hGiftAfterDeclaration['table'], $hGiftAfterDeclaration['key'])] = true;
foreach ([$keptG1, $keptG2] as $keptRow) {
    $allowedH[ge_keyText('tblGivingKeptDonors', ['keptDonorID' => (int) ($keptRow['keptDonorID'] ?? 0)])] = true;
}
$unexpectedH = ge_unexpectedChanges($printsBeforeH, ge_snapshot(), $allowedH);
ge_ok('ANOTHER DONOR is untouched, and so is everything else: across the whole database only the erased donor\'s account, request, two un-kept gifts, statement record and envelope changed, and only their two kept rows were added',
    $unexpectedH === [] && array_map('ge_row', $k) === $kWas && is_file($issuedK['file']) === true
    && (int) ge_one('SELECT COUNT(*) AS n FROM tblGivingKeptDonors WHERE donorID = ?', 'i', [P_H])['n'] === 2
    && (int) ge_one('SELECT COUNT(*) AS n FROM tblGivingKeptDonors WHERE donorID = ?', 'i', [P_K])['n'] === 0,
    implode('; ', array_slice($unexpectedH, 0, 8)));

$preview = Giving::statementsPreview(SITE_G1, $ago(800), $todayG1);
// ⚠️ statementHtml(), not renderStatementPdf() (#999 round 4): the PDF step
//    needs dompdf, which no test copy ships, so renderStatementPdf() answered
//    false here WHATEVER the erased-donor refusal did — measured, deleting the
//    refusal left this check green. statementHtml() is where the refusal lives
//    and answers without dompdf, so it fails if the refusal goes.
ge_ok('an erased donor is never offered a new statement: the bulk list leaves them out (and still lists the two donors who have not been erased), and rendering one for them is refused',
    array_map('intval', array_column($preview, 'donorID')) === [P_I, P_K] && Giving::isErasedDonor(SITE_G1, P_H) === true
    && Giving::isErasedDonor(SITE_G1, P_K) === false && Giving::statementHtml(SITE_G1, P_H, $ago(330), $ago(250), 'x') === false
    && file_get_contents($issuedH['file']) === 'made-up statement for ' . P_H, json_encode($preview));
$regen = Giving::renderStatementBatch(SITE_G1, $ago(330), $ago(250), 0, true);
ge_ok('"regenerate" for that period does not un-link the erased donor\'s kept statement (it would have been replaced by one in the name "[Deleted User]")',
    (ge_row($h['statement'])['pdfPath'] ?? null) === $issuedH['file'] && ge_row($k['statement'])['pdfPath'] === null && $regen['remaining'] === 1,
    json_encode([ge_row($h['statement']), $regen]));
ge_q('UPDATE tblGivingStatementLog SET pdfPath = ? WHERE logID = ?', 'si', [$issuedK['file'], ge_id($k['statement'])]);

// A donor WITHOUT a declaration or a statement.
$resultI = ge_execute(REQ_I, P_I);
$iNow    = array_map('ge_row', $i);
$lineI   = array_values(array_filter(ge_audit(REQ_I), static fn (array $l): bool => $l['tableName'] === 'GivingRecords'));
ge_ok('A DONOR WITHOUT A TAX DECLARATION: both gifts keep their amount, date and method and lose the name at once; no name is kept anywhere; and the statement they made for themselves is deleted',
    is_array($resultI) === true && $resultI['failed'] === 0
    && ge_same($iWas['giftOne'], $iNow['giftOne'], ['donorID', 'donorName']) === true && ge_same($iWas['giftTwo'], $iNow['giftTwo'], ['donorID', 'donorName']) === true
    && $iNow['giftOne']['donorID'] === null && $iNow['giftTwo']['donorID'] === null && (int) $iNow['giftOne']['amountPence'] === 1500
    && $iNow['giftTwo']['donatedAt'] === $ago(20)
    && (int) ge_one('SELECT COUNT(*) AS n FROM tblGivingKeptDonors WHERE donorID = ?', 'i', [P_I])['n'] === 0
    && is_file($ownFileI) === false
    && count($lineI) === 1 && $lineI[0]['action'] === 'anonymise'
    && str_contains((string) $lineI[0]['details'], 'nothing has to be kept with the donor\'s name. 2 gifts keep the amount, date and method and no longer name the donor'),
    $resultI instanceof Throwable ? $resultI->getMessage() : json_encode([$iNow, $lineI]));

ge_ok('A STATEMENT FILE WHOSE NAME GIVES NO PERIOD is KEPT at an organisation keeping the donor\'s name (Hana, after her erasure) and DELETED at one keeping nothing of the donor\'s (Ian) - as the statement record\'s reason and Delete my account say, and as the account summary says of the first half (#703 rounds 11 and 12)',
    is_file($noPeriodH) === true && file_get_contents($noPeriodH) === 'made-up statement, period not in its name'
    && is_file($noPeriodI) === false,
    json_encode([is_file($noPeriodH), is_file($noPeriodI)]));
ge_ok('A STATEMENT FILE WHOSE PERIOD HAS AN IMPOSSIBLE END and lists a gift that LOST the donor\'s name is DELETED, on every engine, as one with a real period is -- never kept and counted as tax evidence (#891, #892; round 2 of the check)',
    is_file($badPeriodH) === false,
    json_encode(['file still there' => is_file($badPeriodH), 'name' => basename($badPeriodH)]));
ge_ok('A STATEMENT WHOSE ONLY KEPT GIFT IS ON ITS LAST DAY is KEPT: the period\'s end is part of it (`<= ?`, never `< ?`) (#892 round 4)',
    is_file($endDayKeptH) === true && file_get_contents($endDayKeptH) === 'made-up statement, kept gift on its last day',
    json_encode(['file still there' => is_file($endDayKeptH), 'name' => basename($endDayKeptH)]));
ge_ok('A STATEMENT WHOSE ONLY KEPT GIFT IS ON ITS FIRST DAY is KEPT: the period\'s start is part of it (`>= ?`, never `> ?`) (#892 round 4)',
    is_file($startDayKeptH) === true && file_get_contents($startDayKeptH) === 'made-up statement, kept gift on its first day',
    json_encode(['file still there' => is_file($startDayKeptH), 'name' => basename($startDayKeptH)]));
ge_ok('A STATEMENT WITH A GIFT THAT LOST THE DONOR\'S NAME ON ITS FIRST DAY is DELETED, though a kept gift is on it too: the unkept gift is inside the period (#892 round 4)',
    is_file($startUnkeptH) === false,
    json_encode(['file still there' => is_file($startUnkeptH), 'name' => basename($startUnkeptH)]));
ge_ok('A STATEMENT WITH A GIFT THAT LOST THE DONOR\'S NAME ON ITS LAST DAY is DELETED, though a kept gift is on it too: the unkept gift is inside the period (`$date <= $to`, never `<`) (#892)',
    is_file($endUnkeptH) === false,
    json_encode(['file still there' => is_file($endUnkeptH), 'name' => basename($endUnkeptH)]));
ge_ok('A STATEMENT FILE WHOSE PERIOD HAS AN IMPOSSIBLE START and lists ONLY a kept gift is KEPT, on every engine -- the case `BETWEEN` decided by server (no gift found on MySQL 8.0/8.4, so deleted) (#891, #892)',
    is_file($badAllKeptH) === true && file_get_contents($badAllKeptH) === 'made-up statement, impossible start, only a kept gift on it',
    json_encode(['file still there' => is_file($badAllKeptH), 'name' => basename($badAllKeptH)]));

// IF THE NAME CANNOT BE KEPT, THE RUN STOPS before the account is emptied.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_L, 'Lee Stopped', 'lee.stopped@selftest.invalid');
$l = ['declaration' => ge_declaration(SITE_G1, P_L, $ago(400), '5 Stop Street', 'ST5 5OP'), 'gift' => ge_gift(SITE_G1, P_L, $ago(30), 900, $catG1)];
$anyInstruction = ge_insert('tblTasks', ['assignedToID' => P_L, 'createdByID' => D], ['parentTaskID' => null]);
ge_ensureParents($anyInstruction);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_L, P_L, 'lee.stopped@selftest.invalid', 'Lee Stopped', 'processing');
$lWas = array_map('ge_row', $l);
ge_trigger('selftest_gdpr_fail_kept', "CREATE TRIGGER `selftest_gdpr_fail_kept` BEFORE INSERT ON `tblGivingKeptDonors` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: the kept name could not be written'");
$resultL1 = ge_execute(REQ_L, P_L);
ge_dropTrigger('selftest_gdpr_fail_kept');
$accountL = ge_one('SELECT fullName, emailAddress, isActive FROM tblUsers WHERE userID = ?', 'i', [P_L]);
$auditL1  = ge_audit(REQ_L);
$requestL = ge_one('SELECT status, userID FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_L]);
ge_ok('IF THE KEPT NAME CANNOT BE WRITTEN, THE RUN STOPS THERE: a plain message, the request back at "pending review", and the account NOT emptied',
    $resultL1 instanceof RuntimeException && str_contains($resultL1->getMessage(), 'stopped before it finished, while keeping the giving records at organisation #' . SITE_G1)
    && str_contains($resultL1->getMessage(), 'back at pending review')
    && $accountL['fullName'] === 'Lee Stopped' && $accountL['emailAddress'] === 'lee.stopped@selftest.invalid' && (int) $accountL['isActive'] === 1
    && $requestL['status'] === 'pending_review' && (int) $requestL['userID'] === P_L,
    $resultL1 instanceof Throwable ? $resultL1->getMessage() . ' | ' . json_encode([$accountL, $requestL]) : json_encode($resultL1));
ge_ok('...nothing after it ran and nothing was half done: the gift still names the donor, the task given to them is untouched, no kept row exists, and the trail holds one line, saying it stopped',
    array_map('ge_row', $l) === $lWas && (int) (ge_row($anyInstruction)['assignedToID'] ?? 0) === P_L
    && (int) ge_one('SELECT COUNT(*) AS n FROM tblGivingKeptDonors WHERE donorID = ?', 'i', [P_L])['n'] === 0
    && count($auditL1) === 1 && $auditL1[0]['action'] === 'failed' && $auditL1[0]['tableName'] === 'GivingRecords'
    && str_contains((string) $auditL1[0]['details'], 'nothing after this step was done'), json_encode($auditL1));
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_L]);
$resultL2 = ge_execute(REQ_L, P_L);
$keptL    = ge_one('SELECT fullName, address, postcode FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_G1, P_L]);
ge_ok('run again with nothing in the way: completed, and the kept row holds the real name and address (it was still on the account to be read)',
    is_array($resultL2) === true && $resultL2['failed'] === 0 && $keptL !== null && $keptL['fullName'] === 'Lee Stopped'
    && $keptL['address'] === '5 Stop Street' && $keptL['postcode'] === 'ST5 5OP'
    && ge_one('SELECT fullName FROM tblUsers WHERE userID = ?', 'i', [P_L])['fullName'] === GdprEraser::TOMBSTONE_NAME,
    $resultL2 instanceof Throwable ? $resultL2->getMessage() : json_encode([$resultL2, $keptL]));

// =============================================================================
ge_section('12', 'The scheduled clearing: never before "confirmed", never on hold, never early, and then everything together (roll-out package A2b)');
// =============================================================================
// Through run_giving_identity_sweep(), the function the nightly job and the
// staff page both run. Organisation 3 now holds Hana's kept row and Lee's. A
// third erased donor, Mo, is added so that one record is a day PAST its date
// and one is exactly ON it.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_M, 'Mo Tomorrow', 'mo.tomorrow@selftest.invalid');
$m = ['declaration' => ge_declaration(SITE_G1, P_M, $ago(900), '7 Morrow Mews', 'MM7 7MM'), 'gift' => ge_gift(SITE_G1, P_M, $ago(10), 600, $catG1)];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_M, P_M, 'mo.tomorrow@selftest.invalid', 'Mo Tomorrow', 'processing');
$resultM = ge_execute(REQ_M, P_M);

// The rule for organisation 3: no year end, one year. So "keep until" is the
// last gift plus two calendar years. Find the two last-gift dates either side
// of the line: the latest one whose record is due TODAY, and the day after
// it, whose record is not. (Searched for rather than subtracted, so that a
// leap day cannot make this test wrong twice every four years.)
//
// "Plus two years" is worked out HERE, by PHP's own calendar, and NOT by the
// code under test. It used to ask GivingRetention::keepUntil(), so when that
// function was made a year short on purpose the dates this section set up
// moved with it and every check below still passed.
$plusYears = static fn (string $date, int $years): string => (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('+' . $years . ' years')->format('Y-m-d');
$boundary  = static function (string $today, int $yearsAfterTheGift) use ($plusYears): array {
    $day = new DateTimeImmutable($today, new DateTimeZone('UTC'));
    for ($back = 366 * ($yearsAfterTheGift + 2); $back >= 0; $back--) {
        $candidate = $day->modify('-' . $back . ' days')->format('Y-m-d');
        if ($plusYears($candidate, $yearsAfterTheGift) >= $today) {
            return ['due' => $day->modify('-' . ($back + 1) . ' days')->format('Y-m-d'), 'notDue' => $candidate];
        }
    }
    throw new RuntimeException('no last-gift date is kept until ' . $today);
};
$edge  = $boundary($todayG1, 2);
$keptH = (int) $keptG1['keptDonorID'];
$keptM = (int) ge_one('SELECT keptDonorID FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_G1, P_M])['keptDonorID'];
$keptLid = (int) ge_one('SELECT keptDonorID FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_G1, P_L])['keptDonorID'];
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$edge['due'], $keptH]);
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID IN (?, ?)', 'sii', [$edge['notDue'], $keptM, $keptLid]);
// CHANGED after the independent check of 12 October 2026. The clearing now
// counts from the LATER of the date on the kept row and the newest gift still
// linked to the donor, so dating the kept row alone no longer sets up the
// boundary: the gifts themselves have to be that old. (That it does count
// from a newer gift is section 14's subject.)
$twoHundredBefore = (new DateTimeImmutable($edge['due'], new DateTimeZone('UTC')))->modify('-200 days')->format('Y-m-d');
ge_q('UPDATE tblGiftAidDeclaration SET validFrom = ? WHERE siteID = ? AND donorID IN (?, ?, ?)', 'siiii', ['2001-01-01', SITE_G1, P_H, P_M, P_L]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$twoHundredBefore, ge_id($h['giftOne'])]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$edge['due'], ge_id($h['giftTwo'])]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID IN (?, ?)', 'sii', [$edge['notDue'], ge_id($m['gift']), ge_id($l['gift'])]);
// All seven of the organisation's own settings exist before anything is
// counted, so that the only rows the job can add are its own two lines.
ge_setting(SITE_G1, GivingRetention::KEY_COUNTRY, '');
ge_setting(SITE_G1, GivingRetention::KEY_SCOPE, GivingRetention::SCOPE_RECEIPTED);
ge_setting(SITE_G1, GivingRetention::KEY_YEARS, '1');
ge_setting(SITE_G1, GivingRetention::KEY_YEAR_END, '');
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED, 'false');
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED_ON, '');
ge_setting(SITE_G1, GivingRetention::KEY_HOLD, 'false');

$tableCounts = static function (): array {
    $counts = [];
    foreach (ge_q("SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME") as $one) {
        $counts[(string) $one['t']] = (int) ge_one('SELECT COUNT(*) AS n FROM `' . $one['t'] . '`')['n'];
    }

    return $counts;
};
$uncleared = static fn (?int $siteId = null): int => (int) ge_one(
    'SELECT COUNT(*) AS n FROM tblGivingKeptDonors k JOIN tblSites s ON s.siteID = k.siteID WHERE k.clearedAt IS NULL' . ($siteId === null ? '' : ' AND k.siteID = ' . $siteId)
)['n'];
$stateH = GivingRetention::stateFor(GivingRetention::ruleForSite(SITE_G1), $edge['due'], $todayG1);
ge_ok('the set-up: three erased donors\' names are kept at organisation 3; one is a day past its keep-until date, the others are kept until today or later; and the portal\'s own date for each agrees with a date worked out independently',
    is_array($resultM) === true && $resultM['failed'] === 0 && $uncleared(SITE_G1) === 3 && $stateH['keepUntil'] < $todayG1
    && $stateH['keepUntil'] === $plusYears($edge['due'], 2)
    && GivingRetention::keepUntil($edge['notDue'], '', 1)['keepUntil'] === $plusYears($edge['notDue'], 2) && $plusYears($edge['notDue'], 2) >= $todayG1
    && (new DateTimeImmutable($edge['due']))->modify('+1 day')->format('Y-m-d') === $edge['notDue'], json_encode([$edge, $stateH]));

$printsBeforeSweep = ge_snapshot();
$countsBeforeSweep = $tableCounts();

// (a) NOT CONFIRMED. The date has passed; nothing may be cleared.
$sweepA = run_giving_identity_sweep();
ge_ok('NOT CONFIRMED: the job clears nothing, though the date has passed, and counts every kept record as waiting; not one row in the database changed',
    $sweepA['cleared'] === 0 && $sweepA['failed'] === 0 && $sweepA['onHold'] === 0 && $sweepA['waiting'] === $uncleared() && $sweepA['waiting'] >= 3
    && GdprEraser::clearKeptGivingIdentity($keptH) === 'not-confirmed'
    && ge_unexpectedChanges($printsBeforeSweep, ge_snapshot(), []) === [] && is_file($issuedH['file']) === true, json_encode($sweepA));

// (b) Confirmed, but ON HOLD.
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED, 'true');
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED_ON, $todayG1);
ge_setting(SITE_G1, GivingRetention::KEY_HOLD, 'true');
$settingRows = static fn (): array => ge_q("SELECT settingID, siteID, settingKey, settingValue FROM tblSettings WHERE settingKey LIKE 'giving.retention.%' ORDER BY settingID");
$allowSettings = static function () use ($settingRows): array {
    $allowed = [];
    foreach ($settingRows() as $row) {
        $allowed[ge_keyText('tblSettings', ['settingID' => (int) $row['settingID']])] = true;
    }

    return $allowed;
};
$sweepB = run_giving_identity_sweep();
ge_ok('ON HOLD: confirmed and past its date, and still the job clears nothing; the three records are counted as held',
    $sweepB['cleared'] === 0 && $sweepB['failed'] === 0 && $sweepB['onHold'] === 3 && $sweepB['waiting'] === $uncleared() - 3
    && GdprEraser::clearKeptGivingIdentity($keptH) === 'on-hold'
    && ge_unexpectedChanges($printsBeforeSweep, ge_snapshot(), $allowSettings()) === [] && is_file($issuedH['file']) === true, json_encode($sweepB));
// A hold typed some other way than this feature's page writes it still holds.
ge_setting(SITE_G1, GivingRetention::KEY_HOLD, 'TRUE');
$holdOdd = GdprEraser::clearKeptGivingIdentity($keptH);
ge_setting(SITE_G1, GivingRetention::KEY_HOLD, 'false');
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED, 'yes');
$confirmedOdd = GdprEraser::clearKeptGivingIdentity($keptH);
ge_ok('a setting typed in an unexpected way falls on the side that clears nothing: a hold of "TRUE" still holds, and only the exact word "true" counts as confirmed',
    $holdOdd === 'on-hold' && $confirmedOdd === 'not-confirmed' && $uncleared(SITE_G1) === 3, json_encode([$holdOdd, $confirmedOdd]));

// (c) Confirmed, no hold, but ONE YEAR MORE: a year early.
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED, 'true');
ge_setting(SITE_G1, GivingRetention::KEY_YEARS, '2');
$sweepC = run_giving_identity_sweep();
ge_ok('A YEAR EARLY: with two years set, the same record has a year still to run and the job clears nothing',
    $sweepC['cleared'] === 0 && $sweepC['failed'] === 0 && $sweepC['onHold'] === 0 && GdprEraser::clearKeptGivingIdentity($keptH) === 'not-due'
    && $uncleared(SITE_G1) === 3 && ge_unexpectedChanges($printsBeforeSweep, ge_snapshot(), $allowSettings()) === [], json_encode($sweepC));

// (d) Confirmed, no hold, one year: Hana's record is a day past its date.
ge_setting(SITE_G1, GivingRetention::KEY_YEARS, '1');
$hBeforeClear   = array_map('ge_row', $h);
$trailBefore    = count(ge_audit(REQ_H));
$activityBefore = (int) ge_one("SELECT COUNT(*) AS n FROM tblActivityLogs WHERE activityType = 'GivingIdentityCleared'")['n'];
$sweepD = run_giving_identity_sweep();
$hCleared = array_map('ge_row', $h);
$keptNow  = ge_one('SELECT * FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptH]);
ge_ok('THE DAY AFTER THE KEEP-UNTIL DATE, confirmed and with no hold: the job clears that one record and no other',
    $sweepD['cleared'] === 1 && $sweepD['failed'] === 0 && $sweepD['onHold'] === 0 && $uncleared(SITE_G1) === 2
    && $keptNow['clearedAt'] !== null, json_encode([$sweepD, $keptNow]));
ge_ok('THE NAME, THE ADDRESS AND THE LINK GO TOGETHER: the kept row is emptied and stamped; both kept gifts lose the donor and keep amount, date and method; the declaration loses address, postcode, sender address, signature and notes and keeps its dates',
    $keptNow['fullName'] === null && $keptNow['address'] === null && $keptNow['postcode'] === null && (int) $keptNow['donorID'] === P_H
    && ge_same($hBeforeClear['giftOne'], $hCleared['giftOne'], ['donorID', 'donorName']) === true && $hCleared['giftOne']['donorID'] === null
    && ge_same($hBeforeClear['giftTwo'], $hCleared['giftTwo'], ['donorID', 'donorName']) === true && $hCleared['giftTwo']['donorID'] === null
    && (int) $hCleared['giftTwo']['amountPence'] === 4000 && $hCleared['giftTwo']['donatedAt'] === $edge['due']
    && ge_same($hBeforeClear['declaration'], $hCleared['declaration'], ['address', 'postcode', 'acceptedIP', 'signaturePath', 'notes']) === true
    && $hCleared['declaration']['address'] === null && $hCleared['declaration']['postcode'] === null && $hCleared['declaration']['acceptedIP'] === null
    && $hCleared['declaration']['signaturePath'] === null && $hCleared['declaration']['notes'] === null
    && $hBeforeClear['declaration']['acceptedIP'] !== null && $hCleared['declaration']['validFrom'] === '2001-01-01',
    json_encode([$keptNow, $hCleared['giftTwo'], $hCleared['declaration']]));
ge_ok('...and THE KEPT STATEMENT FILES go with them, the one the donor made for themselves included: deleted from disk, and the record no longer points at a file; the record itself, its totals and its period stay',
    is_file($issuedH['file']) === false && is_file($ownAllKeptH) === false && is_file($noPeriodH) === false
    && is_file($badAllKeptH) === false && is_file($endDayKeptH) === false && is_file($startDayKeptH) === false
    && ge_same($hBeforeClear['statement'], $hCleared['statement'], ['pdfPath']) === true
    && $hCleared['statement']['pdfPath'] === null && $hCleared['statement']['totalPence'] === $hBeforeClear['statement']['totalPence'],
    json_encode([is_file($issuedH['file']), $hCleared['statement']]));
$trail     = ge_audit(REQ_H);
$clearLine = $trail[count($trail) - 1];
ge_ok('WITH AN AUDIT LINE, on the ORIGINAL erasure request\'s trail: it says the date has passed, what the name was removed from, that nothing was deleted, and how the date was worked out; it names nobody; and the chain still verifies',
    count($trail) === $trailBefore + 1 && $clearLine['action'] === 'anonymise' && $clearLine['tableName'] === 'GivingRecords'
    && $clearLine['recordKey'] === 'organisation #' . SITE_G1
    && str_contains((string) $clearLine['details'], 'was ' . GivingRetention::dateInWords($stateH['keepUntil']) . ' and has passed')
    // 3 since #703 round 11: the kept file whose name gives no period goes too.
    // 4 since #891/#892: so does the kept file whose period has an impossible start ($badAllKeptH);
    // 6 since its round 4: and the two whose kept gift is on a period's first or last day.
    && str_contains((string) $clearLine['details'], 'removed from 2 gifts, 1 tax declaration and the record that held them, and 6 kept statement files were deleted')
    && str_contains((string) $clearLine['details'], 'no record was deleted')
    && str_contains((string) $clearLine['details'], '1 year, confirmed on ' . GivingRetention::dateInWords($todayG1))
    && preg_match('/Hana|Kept Lane/', (string) $clearLine['details']) !== 1 && GdprEraser::verifyAuditChain(REQ_H) === true,
    json_encode($clearLine));
$activity = ge_q("SELECT activityDescription FROM tblActivityLogs WHERE activityType = 'GivingIdentityCleared' ORDER BY logID DESC LIMIT 1");
ge_ok('...and one line in the activity log for that organisation, with the count and no name',
    (int) ge_one("SELECT COUNT(*) AS n FROM tblActivityLogs WHERE activityType = 'GivingIdentityCleared'")['n'] === $activityBefore + 1
    && str_contains((string) ($activity[0]['activityDescription'] ?? ''), 'Organisation #' . SITE_G1 . ': the keep-until date had passed for 1 erased donor(s)')
    && str_contains((string) ($activity[0]['activityDescription'] ?? ''), 'Hana') === false, json_encode($activity));
ge_ok('A RECORD KEPT UNTIL TODAY IS NOT CLEARED TODAY: the two donors whose date is today still have their names, their declarations and their gifts exactly as they were',
    GdprEraser::clearKeptGivingIdentity($keptM) === 'not-due' && array_map('ge_row', $m)['declaration']['address'] === '7 Morrow Mews'
    && (int) array_map('ge_row', $m)['gift']['donorID'] === P_M
    && ge_one('SELECT fullName FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptM])['fullName'] === 'Mo Tomorrow'
    && ge_one('SELECT fullName FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptLid])['fullName'] === 'Lee Stopped');
$keptG2Now = ge_one('SELECT * FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_G2, P_H]);
ge_ok('ANOTHER ORGANISATION\'S RECORDS of the same donor are untouched: its kept row still holds the name, its gifts still carry the donor, and its statement file is still there',
    $keptG2Now === $keptG2 && $hCleared['giftAllOne'] === $hBeforeClear['giftAllOne'] && $hCleared['giftAllTwo'] === $hBeforeClear['giftAllTwo']
    && (int) $hCleared['giftAllTwo']['donorID'] === P_H && is_file($fileAllH) === true, json_encode($keptG2Now));

// Row counts in every table: nothing was deleted anywhere.
$countsAfterSweep = $tableCounts();
$differ = [];
foreach ($countsAfterSweep as $table => $count) {
    if ($count !== ($countsBeforeSweep[$table] ?? null)) {
        $differ[$table] = $count - (int) ($countsBeforeSweep[$table] ?? 0);
    }
}
ge_ok('NOTHING WAS DELETED: across all ' . count($countsAfterSweep) . ' tables the number of rows is the same as before the job ran, apart from one new audit line and one new activity-log line',
    $differ === ['tblActivityLogs' => 1, 'tblErasureAudit' => 1] && count($countsAfterSweep) > 200, json_encode($differ));
// And nothing else changed: only Hana's rows at organisation 3.
$allowedSweep = $allowSettings() + [ge_keyText('tblGivingKeptDonors', ['keptDonorID' => $keptH]) => true];
foreach (['giftOne', 'giftTwo', 'declaration', 'statement'] as $name) {
    $allowedSweep[ge_keyText($h[$name]['table'], $h[$name]['key'])] = true;
}
$afterSweep       = ge_snapshot();
$unexpectedSweep  = array_values(array_filter(
    ge_unexpectedChanges($printsBeforeSweep, $afterSweep, $allowedSweep),
    static fn (string $line): bool => str_starts_with($line, 'tblActivityLogs#') === false
));
ge_ok('...and across the whole database nothing changed but that donor\'s two gifts, declaration, statement record and kept row at that one organisation',
    $unexpectedSweep === [], implode('; ', array_slice($unexpectedSweep, 0, 8)));

// (e) A second run changes nothing.
$sweepE = run_giving_identity_sweep();
ge_ok('A SECOND RUN changes nothing: nothing is cleared twice, no second line is written, and asking for that record again says it is already cleared',
    $sweepE['cleared'] === 0 && $sweepE['failed'] === 0 && count(ge_audit(REQ_H)) === $trailBefore + 1
    && GdprEraser::clearKeptGivingIdentity($keptH) === 'already-cleared' && GdprEraser::clearKeptGivingIdentity(999999999) === 'gone'
    && ge_unexpectedChanges($afterSweep, ge_snapshot(), []) === [], json_encode($sweepE));
ge_ok('once cleared, the gifts are no longer in the tax claim file under any name, and the donor is still not offered a statement',
    str_contains(Giving::buildHmrcCsv(SITE_G1, $ago(800), $todayG1), '12 Kept Lane') === false
    && str_contains(Giving::buildHmrcCsv(SITE_G1, $ago(800), $todayG1), 'Deleted') === false
    && Giving::isErasedDonor(SITE_G1, P_H) === true && Giving::statementHtml(SITE_G1, P_H, $ago(330), $ago(250), 'x') === false);

// (f) A kept file that cannot be deleted: nothing is cleared, and the next run tries again.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => 5, 'timezone' => 'America/New_York']);
$catG3 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => 5]));
ge_user(P_N, 'Nia Stuck', 'nia.stuck@selftest.invalid');
$nGift = ge_gift(5, P_N, $ago(5), 300, $catG3);
$nDecl = ge_declaration(5, P_N, $ago(900), '1 Stuck Row', 'SR1 1SR');
$issuedN = ge_statement(5, P_N, $ago(40), $ago(1), 'nia.stuck@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_N, P_N, 'nia.stuck@selftest.invalid', 'Nia Stuck', 'processing');
$resultN = ge_execute(REQ_N, P_N);
$keptN   = (int) (ge_one('SELECT keptDonorID FROM tblGivingKeptDonors WHERE siteID = 5 AND donorID = ?', 'i', [P_N])['keptDonorID'] ?? 0);
// The date the clearing goes by is the same for every organisation: the last place on Earth's. (This worked out
// New York's OWN date, which is what the clearing asked before #604.)
$todayG3 = $todayG1;
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$boundary($todayG3, 2)['due'], $keptN]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$boundary($todayG3, 2)['due'], ge_id($nGift)]);
ge_setting(5, GivingRetention::KEY_YEARS, '1');
ge_setting(5, GivingRetention::KEY_CONFIRMED, 'true');
$dirN = dirname($issuedN['file']);
chmod($dirN, 0500);
$stuck   = GdprEraser::clearKeptGivingIdentity($keptN);
$sweepF  = run_giving_identity_sweep();
chmod($dirN, 0700);
$nRow = ge_one('SELECT fullName, address, clearedAt FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptN]);
ge_ok('A KEPT FILE THAT CANNOT BE DELETED: nothing is cleared for that donor (the name, the gift\'s donor and the file all stay) and the job reports it as failed, not as done',
    is_array($resultN) === true && $resultN['failed'] === 0 && $stuck === 'failed' && $sweepF['failed'] === 1 && $sweepF['cleared'] === 0
    && $nRow['fullName'] === 'Nia Stuck' && $nRow['clearedAt'] === null && (int) ge_row($nGift)['donorID'] === P_N
    && ge_row($nDecl)['address'] === '1 Stuck Row' && is_file($issuedN['file']) === true,
    ($isRoot === true ? 'THIS RUN IS ROOT, which a read-only folder cannot stop: run it as an ordinary user. ' : '') . json_encode([$stuck, $sweepF, $nRow]));

// The WHOLE sweep, as the scheduled job calls it. Its other parts delete old
// log rows and old registrations, which is why it is run once and last.
// (The made-up events carry a made-up number of days to keep registrations
// for, which is far too large for the database's date arithmetic. That part
// of the sweep is not what is being tested here, so it is given a real one.)
ge_q('UPDATE tblEvents SET registrationRetentionDays = NULL');
$full = run_retention_sweep();
$nRow = ge_one('SELECT fullName, clearedAt FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptN]);
ge_ok('THE JOB ITSELF: with the file now deletable, the whole sweep clears that record, reports it under its own name, and does NOT count it as a deletion',
    $full['givingIdentityCleared'] === 1 && $full['givingIdentityFailed'] === 0 && $nRow['fullName'] === null && $nRow['clearedAt'] !== null
    && is_file($issuedN['file']) === false && array_key_exists('givingIdentityOnHold', $full) === true && array_key_exists('givingIdentityWaiting', $full) === true
    // 🧮 `totalDeleted` is the sum of the figures for rows really DELETED, and
    //    #714 added transcripts to it. This clause named three of the four
    //    until then, which was a formula the code contradicted — AND IT COULD
    //    NOT FAIL, because this world's tblTranscript rows are orphans
    //    (ge_insert() writes with FOREIGN_KEY_CHECKS off and never makes the
    //    parent recording), so the sweep's INNER JOIN can never reach them and
    //    the transcript figure is always 0. An independent check measured that
    //    by backdating every date in the world and watching nothing be
    //    deleted. Naming the fourth term keeps the clause honest even while
    //    that term is 0 here.
    //    #1037 added remembered map answers (-1 when that part could not
    //    run, which counts as 0), named here for the same reason.
    && $full['totalDeleted'] === $full['activityDeleted'] + $full['errorsDeleted']
        + $full['registrationsDeleted'] + $full['transcriptsDeleted'] + max(0, $full['geocodeCacheDeleted']), json_encode($full));
// A donor whose last gift is so old that the keep-until date has ALREADY
// passed on the day they are erased, at an organisation that has confirmed
// its figure and has no hold. Nothing has to be kept any longer, so the
// erasure clears it there and then, by the same guarded routine the job uses.
// (Otherwise an organisation that never switched the nightly job on would
// keep such a name for ever.)
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_O, 'Ola Overdue', 'ola.overdue@selftest.invalid');
$o = ['declaration' => ge_declaration(5, P_O, $ago(3000), '4 Overdue Oval', 'OV4 4OV'), 'gift' => ge_gift(5, P_O, $ago(2000), 450, $catG3)];
$issuedO = ge_statement(5, P_O, $ago(2100), $ago(1900), 'ola.overdue@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_O, P_O, 'ola.overdue@selftest.invalid', 'Ola Overdue', 'processing');
$oWas    = array_map('ge_row', $o);
$resultO = ge_execute(REQ_O, P_O);
$oNow    = array_map('ge_row', $o);
$keptO   = ge_one('SELECT fullName, address, postcode, clearedAt, lastGiftDate FROM tblGivingKeptDonors WHERE siteID = 5 AND donorID = ?', 'i', [P_O]);
$linesO  = array_values(array_filter(ge_audit(REQ_O), static fn (array $l): bool => $l['tableName'] === 'GivingRecords'));
ge_ok('ALREADY PAST ITS DATE AT ERASURE (a last gift about five and a half years ago, one year kept, confirmed, no hold): the erasure records what would have been kept and clears it in the same run, with both lines on the trail, in that order; the gift keeps its amount and date',
    is_array($resultO) === true && $resultO['failed'] === 0
    && (ge_one('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_O])['status'] ?? '') === 'completed'
    && $keptO !== null && $keptO['fullName'] === null && $keptO['address'] === null && $keptO['clearedAt'] !== null && $keptO['lastGiftDate'] === $ago(2000)
    && $oNow['gift']['donorID'] === null && (int) $oNow['gift']['amountPence'] === 450 && $oNow['gift']['donatedAt'] === $ago(2000)
    && $oNow['declaration']['address'] === null && $oWas['declaration']['address'] === '4 Overdue Oval' && is_file($issuedO['file']) === false
    && count($linesO) === 2 && $linesO[0]['action'] === 'retain' && str_contains((string) $linesO[0]['details'], 'keep the donor\'s details on this record until')
    && $linesO[1]['action'] === 'anonymise' && str_contains((string) $linesO[1]['details'], 'and has passed')
    && preg_match('/Ola|Overdue Oval/', (string) $linesO[0]['details'] . (string) $linesO[1]['details']) !== 1
    && GdprEraser::verifyAuditChain(REQ_O) === true,
    $resultO instanceof Throwable ? $resultO->getMessage() : json_encode([$keptO, $oNow['gift'], $linesO]));

// (#491, 3 November 2026: this used to be called as
// `preview_retention_counts(365, 365)`. The two numbers are gone — one pair of
// figures for the whole installation is exactly what that issue was about, and
// the counts are now worked out one organisation at a time inside the
// function. The per-organisation behaviour itself is proved against real rows
// by section F of tools/retention-caps-selftest.php.)
$previewCounts = preview_retention_counts();
ge_ok('the page\'s preview counts the same records by the same rule: none due now, and the waiting, held and not-yet-due figures add up to every name still kept',
    $previewCounts['givingIdentityDue'] === 0
    && $previewCounts['givingIdentityOnHold'] + $previewCounts['givingIdentityWaiting'] + $previewCounts['givingIdentityNotDue'] === $uncleared()
    && $previewCounts['givingIdentityNotDue'] >= 2, json_encode($previewCounts));

// =============================================================================
ge_section('13', 'The settings: a country per organisation, and a save that cannot clear records by a slip (roll-out package A2b)');
// =============================================================================
$givingSettings = static fn (?int $siteId): array => array_column(ge_q(
    "SELECT settingKey, settingValue FROM tblSettings WHERE settingKey LIKE 'giving.retention.%' AND siteID " . ($siteId === null ? 'IS NULL' : '= ' . $siteId) . ' ORDER BY settingKey'
), 'settingValue', 'settingKey');
$real = GivingRetention::data();
$foundCode  = '';
$raisedCode = '';
foreach (array_keys($real['countries']) as $code) {
    $kind = GivingRetention::suggestionFor((string) $code)['kind'];
    if ($kind === 'found' && $foundCode === '') {
        $foundCode = (string) $code;
    } elseif ($kind === 'raised' && $raisedCode === '') {
        $raisedCode = (string) $code;
    }
}
$form = static fn (array $over = []): array => $over + ['countryCode' => '', 'scope' => 'receipted', 'years' => '', 'confirmed' => '', 'yearEndMonth' => '', 'yearEndDay' => '', 'hold' => '', 'understood' => ''];

// THE COUNTRY TRAP. An organisation's POSTAL address may say "GB"; one that
// has not chosen a country FOR THESE RULES must not be treated as British
// because of it. The address's country is set here by the test itself: until
// #942 this check leaned on the install script seeding "GB" for every
// installation, and since #942 (D-133) the script seeds no country at all, so
// without this line the premise would simply be false.
ge_setting(SITE_G2, 'org.address.countryCode', 'GB');
$ruleG2 = GivingRetention::ruleForSite(SITE_G2);
ge_ok('AN ORGANISATION WITH NO COUNTRY SET gets the flagged placeholder (' . $real['placeholderYears'] . ' years), even though its own postal address says "GB"',
    App::settingForSite('org.address.countryCode', SITE_G2) === 'GB' && $ruleG2['countryCode'] === '' && $ruleG2['suggestion']['kind'] === 'placeholder'
    && $ruleG2['suggestion']['why'] === 'country-not-set' && $ruleG2['years'] === $real['placeholderYears'] && $ruleG2['confirmed'] === false,
    json_encode([$ruleG2['countryCode'], $ruleG2['suggestion']['kind'], $ruleG2['years']]));

$before = [$givingSettings(SITE_G2), $givingSettings(SITE_G1), $givingSettings(null)];
$refusals = [
    'a country not in the list' => $form(['countryCode' => 'QQ']),
    'a country that is not two letters' => $form(['countryCode' => 'GBR']),
    'a "which gifts" value outside the two' => $form(['scope' => 'none']),
    'nought years' => $form(['years' => '0']),
    'fifty-one years' => $form(['years' => '51']),
    'years in words' => $form(['years' => 'six']),
    'a year end of 29 February' => $form(['yearEndMonth' => '2', 'yearEndDay' => '29']),
    'a year end of 31 April' => $form(['yearEndMonth' => '4', 'yearEndDay' => '31']),
    'a month with no day' => $form(['yearEndMonth' => '4']),
    'a thirteenth month' => $form(['yearEndMonth' => '13', 'yearEndDay' => '1']),
];
$accepted = [];
foreach ($refusals as $what => $posted) {
    $answer = GivingRetention::saveForSite($mysqli, SITE_G2, $posted);
    if ($answer['saved'] !== false || $answer['type'] !== 'danger' || str_contains($answer['message'], 'Nothing was saved') === false) {
        $accepted[] = $what;
    }
}
ge_ok('A VALUE OUTSIDE ITS LIST REFUSES THE WHOLE SAVE (' . count($refusals) . ' kinds tried), with a message, and not one setting of any organisation changes',
    $accepted === [] && [$givingSettings(SITE_G2), $givingSettings(SITE_G1), $givingSettings(null)] === $before, implode(', ', $accepted));

$saved   = GivingRetention::saveForSite($mysqli, SITE_G2, $form(['countryCode' => strtolower($foundCode), 'scope' => 'all', 'yearEndMonth' => '4', 'yearEndDay' => '5']));
$ruleG2  = GivingRetention::ruleForSite(SITE_G2);
$wanted  = GivingRetention::suggestionFor($foundCode);
ge_ok('choosing a country follows the portal\'s suggestion for it (' . $foundCode . ': ' . $wanted['years'] . ' years), without confirming anything; the year end is stored as month and day',
    $saved['saved'] === true && $ruleG2['countryCode'] === $foundCode && $ruleG2['years'] === $wanted['years'] && $ruleG2['yearsOwn'] === null
    && $ruleG2['confirmed'] === false && $ruleG2['yearEnd'] === '04-05' && $ruleG2['scope'] === 'all'
    && [$givingSettings(SITE_G1), $givingSettings(null)] === [$before[1], $before[2]], json_encode([$saved, $givingSettings(SITE_G2)]));
if ($raisedCode !== '') {
    GivingRetention::saveForSite($mysqli, SITE_G2, $form(['countryCode' => $raisedCode, 'scope' => 'all', 'yearEndMonth' => '4', 'yearEndDay' => '5']));
}
$raisedRule = GivingRetention::ruleForSite(SITE_G2);
ge_ok('a country whose figure is under the minimum is followed at the MINIMUM (' . $raisedCode . ': found ' . ($raisedRule['suggestion']['yearsFound'] ?? '?') . ', suggested ' . $raisedRule['years'] . ')',
    $raisedCode !== '' && $raisedRule['suggestion']['kind'] === 'raised' && $raisedRule['years'] === $real['minimumSuggestedYears']
    && $raisedRule['suggestion']['yearsFound'] < $real['minimumSuggestedYears'], json_encode($raisedRule['suggestion']['kind']));

// "Confirmed on" is a date PEOPLE READ, so it is the organisation's OWN date (Auckland's), not the last place on
// Earth's, which is a day or two behind it at every hour. Auckland's date is read here just before the save and
// just after it, and the stored date must be one of those two (they differ only when its midnight falls between).
// (This allowed "today or the day before" in Auckland, and the day before is exactly what the last place's date
// is there: so when #604 stored THAT date by mistake, this check passed. Found by the second check.)
$ownDateG2 = static fn (): string => ge_now()->setTimezone(new DateTimeZone('Pacific/Auckland'))->format('Y-m-d'); // worked out here, not by the code under test
$todayG2   = $ownDateG2();
$ticked    = GivingRetention::saveForSite($mysqli, SITE_G2, $form(['countryCode' => $foundCode, 'scope' => 'all', 'confirmed' => '1', 'yearEndMonth' => '4', 'yearEndDay' => '5']));
$ruleG2    = GivingRetention::ruleForSite(SITE_G2);
ge_ok('TICKING "CONFIRMED" fixes the figure: the suggestion on screen is written into the organisation\'s own setting, with today\'s date where the organisation IS (Auckland\'s own, which is ahead of the date the clearing goes by)',
    $ticked['saved'] === true && $ruleG2['confirmed'] === true && $ruleG2['yearsOwn'] === $wanted['years'] && $ruleG2['years'] === $wanted['years']
    && in_array($ruleG2['confirmedOn'], [$todayG2, $ownDateG2()], true) === true && $ruleG2['confirmedOn'] > $todayG1
    && $givingSettings(SITE_G2)[GivingRetention::KEY_YEARS] === (string) $wanted['years'],
    json_encode([$ticked, $givingSettings(SITE_G2), 'Auckland\'s own date' => $todayG2, 'the last place\'s' => $todayG1]));
$changed = GivingRetention::saveForSite($mysqli, SITE_G2, $form(['countryCode' => $foundCode, 'scope' => 'all', 'years' => (string) ($wanted['years'] + 3), 'confirmed' => '1', 'yearEndMonth' => '4', 'yearEndDay' => '5']));
$ruleG2  = GivingRetention::ruleForSite(SITE_G2);
ge_ok('CHANGING THE FIGURE UN-TICKS IT, even with the box still ticked: saved, not confirmed any more, and the message says to tick it again once the new figure is confirmed',
    $changed['saved'] === true && $changed['type'] === 'warning' && $ruleG2['confirmed'] === false && $ruleG2['confirmedOn'] === ''
    && $ruleG2['yearsOwn'] === $wanted['years'] + 3 && str_contains($changed['message'], 'no longer marked as confirmed')
    && str_contains($changed['message'], 'nothing will be cleared until it is'), json_encode([$changed, $givingSettings(SITE_G2)]));
// CHANGING THE COUNTRY UN-TICKS IT TOO, with the figure left exactly as it
// was. The figure was confirmed against one country's rules; it says nothing
// about another's. (Added after the independent check of 12 October 2026: it
// took this out of the save and no check noticed.)
$otherCode = '';
foreach (array_keys($real['countries']) as $code) {
    if ((string) $code !== $foundCode) {
        $otherCode = (string) $code;
        break;
    }
}
$nine      = $form(['countryCode' => $foundCode, 'scope' => 'all', 'years' => '9', 'confirmed' => '1', 'yearEndMonth' => '4', 'yearEndDay' => '5']);
$confirmed = GivingRetention::saveForSite($mysqli, SITE_G2, $nine);
$ruleNine  = GivingRetention::ruleForSite(SITE_G2);
$moved     = GivingRetention::saveForSite($mysqli, SITE_G2, ['countryCode' => $otherCode] + $nine);
$ruleMoved = GivingRetention::ruleForSite(SITE_G2);
ge_ok('CHANGING THE COUNTRY UN-TICKS IT, with the same figure and the box still ticked (' . $foundCode . ' to ' . $otherCode . ', 9 years both times): saved, the new country is stored, and it is no longer confirmed',
    $otherCode !== '' && $confirmed['saved'] === true && $ruleNine['confirmed'] === true && $ruleNine['yearsOwn'] === 9 && $ruleNine['countryCode'] === $foundCode
    && $moved['saved'] === true && $moved['type'] === 'warning' && $ruleMoved['countryCode'] === $otherCode && $ruleMoved['yearsOwn'] === 9
    && $ruleMoved['confirmed'] === false && $ruleMoved['confirmedOn'] === '' && str_contains($moved['message'], 'no longer marked as confirmed'),
    json_encode([$confirmed, $moved, $givingSettings(SITE_G2)]));
$lower = GivingRetention::saveForSite($mysqli, SITE_G2, $form(['countryCode' => $foundCode, 'scope' => 'all', 'years' => '1', 'yearEndMonth' => '4', 'yearEndDay' => '5']));
ge_ok('a figure below the suggestion is saved, not blocked, and the message says what the suggestion is',
    $lower['saved'] === true && $lower['type'] === 'warning' && GivingRetention::ruleForSite(SITE_G2)['yearsOwn'] === 1
    && str_contains($lower['message'], 'You have set 1 year. Our suggestion is ' . $wanted['years'] . '.'), json_encode($lower));

// A SLIP OF THE FINGER MUST NOT CLEAR RECORDS. Organisation 3 still keeps two
// names. Make their dates long past and the rule unconfirmed: nothing is due.
// Confirming would make both due at once.
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID IN (?, ?)', 'sii', [$ago(4000), $keptM, $keptLid]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID IN (?, ?)', 'sii', [$ago(4000), ge_id($m['gift']), ge_id($l['gift'])]);
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED, 'false');
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED_ON, '');
$beforeG1 = $givingSettings(SITE_G1);
$slip     = GivingRetention::saveForSite($mysqli, SITE_G1, $form(['years' => '1', 'confirmed' => '1']));
ge_ok('A SAVE THAT WOULD CLEAR KEPT RECORDS IS REFUSED until the administrator ticks that they understand: it says how many (2), saves nothing, and the names are still kept',
    $slip['saved'] === false && $slip['newlyDue'] === 2 && str_contains($slip['message'], 'remove the name and address of 2 erased donors')
    && str_contains($slip['message'], 'Nothing was saved') && $givingSettings(SITE_G1) === $beforeG1
    && run_giving_identity_sweep()['cleared'] === 0 && $uncleared(SITE_G1) === 2, json_encode($slip));
// The same through the hold switch: confirmed and held, then the hold taken off.
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED, 'true');
ge_setting(SITE_G1, GivingRetention::KEY_CONFIRMED_ON, $todayG1);
ge_setting(SITE_G1, GivingRetention::KEY_HOLD, 'true');
$beforeG1 = $givingSettings(SITE_G1);
$unhold   = GivingRetention::saveForSite($mysqli, SITE_G1, $form(['years' => '1', 'confirmed' => '1']));
ge_ok('...and so is switching a HOLD off when records are past their date',
    $unhold['saved'] === false && $unhold['newlyDue'] === 2 && $givingSettings(SITE_G1) === $beforeG1 && $uncleared(SITE_G1) === 2, json_encode($unhold));
$g2Before   = [$givingSettings(SITE_G2), $givingSettings(null)];
$understood = GivingRetention::saveForSite($mysqli, SITE_G1, $form(['years' => '1', 'confirmed' => '1', 'understood' => '1']));
ge_ok('with the box ticked it saves, says how many records will be cleared at the next run, and ANOTHER ORGANISATION\'S settings and the installation-wide defaults are untouched',
    $understood['saved'] === true && $understood['newlyDue'] === 2 && str_contains($understood['message'], '2 kept donor records are now past the keep-until date')
    && GivingRetention::ruleForSite(SITE_G1)['hold'] === false && GivingRetention::ruleForSite(SITE_G1)['confirmed'] === true
    && [$givingSettings(SITE_G2), $givingSettings(null)] === $g2Before && $understood['changes'] !== [], json_encode($understood));
// A VALUE SET FOR THE WHOLE INSTALLATION IS NOT AN ORGANISATION'S OWN. A
// global administrator can edit the installation-wide rows in the general
// settings editor. If an organisation inherited them, one such edit would
// "confirm" a figure for every organisation that had never opened the page.
$defaultsWere = $givingSettings(null);
$bare         = SITE_2; // an organisation with no giving-records settings of its own
foreach ([GivingRetention::KEY_CONFIRMED => 'true', GivingRetention::KEY_CONFIRMED_ON => $todayG1, GivingRetention::KEY_YEARS => '1',
    GivingRetention::KEY_COUNTRY => $foundCode, GivingRetention::KEY_SCOPE => 'all', GivingRetention::KEY_YEAR_END => '01-01'] as $key => $value) {
    ge_q('UPDATE tblSettings SET settingValue = ? WHERE settingKey = ? AND siteID IS NULL', 'ss', [$value, $key]);
}
$inherited = GivingRetention::ruleForSite($bare);
$dueAnyway = GivingRetention::stateFor($inherited, $ago(4000))['state'];
ge_q("UPDATE tblSettings SET settingValue = 'true' WHERE settingKey = ? AND siteID IS NULL", 's', [GivingRetention::KEY_HOLD]);
$heldEverywhere = [GivingRetention::ruleForSite($bare)['hold'], GivingRetention::ruleForSite(SITE_G1)['hold'], GivingRetention::ruleForSite(SITE_G2)['hold']];
foreach ($defaultsWere as $key => $value) {
    ge_q('UPDATE tblSettings SET settingValue = ? WHERE settingKey = ? AND siteID IS NULL', 'ss', [$value, $key]);
}
ge_ok('AN INSTALLATION-WIDE "CONFIRMED" CONFIRMS NOBODY: with the installation-wide rows set to confirmed, one year, a country, every gift and a year end, an organisation with no settings of its own is still unconfirmed, with no country, the placeholder, the narrower rule and no year end, and a record ten years old is not due; only an installation-wide HOLD reaches every organisation',
    $givingSettings($bare) === [] && $inherited['confirmed'] === false && $inherited['confirmedOn'] === '' && $inherited['yearsOwn'] === null
    && $inherited['countryCode'] === '' && $inherited['years'] === $real['placeholderYears'] && $inherited['scope'] === 'receipted'
    && $inherited['yearEnd'] === '' && $inherited['hold'] === false && $dueAnyway === 'not-confirmed'
    && $heldEverywhere === [true, true, true] && $givingSettings(null) === $defaultsWere
    && GivingRetention::ruleForSite(SITE_G1)['hold'] === false,
    json_encode([$inherited['confirmed'], $inherited['yearsOwn'], $inherited['countryCode'], $inherited['scope'], $dueAnyway, $heldEverywhere]));
$keptLinks = array_column(ge_q(
    "SELECT CONSTRAINT_NAME AS name, DELETE_RULE AS rule FROM information_schema.REFERENTIAL_CONSTRAINTS "
    . "WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tblGivingKeptDonors' ORDER BY CONSTRAINT_NAME"
), 'rule', 'name');
$deleteAccount = 'deleted';
try {
    ge_q('DELETE FROM tblUsers WHERE userID = ?', 'i', [P_M]);
} catch (mysqli_sql_exception $e) {
    $deleteAccount = (int) $e->getCode() === 1451 ? 'refused' : 'another error: ' . $e->getMessage();
}
ge_ok('THE DATABASE ITSELF GUARDS THE KEPT NAME: deleting an account row that a kept name points at is refused, never passed on to the kept row; and losing the erasure request would leave the kept row in place',
    in_array($keptLinks['fk_gkd_donor'] ?? '', ['RESTRICT', 'NO ACTION'], true) === true && ($keptLinks['fk_gkd_request'] ?? '') === 'SET NULL'
    && in_array($keptLinks['fk_gkd_site'] ?? '', ['RESTRICT', 'NO ACTION'], true) === true && count($keptLinks) === 3
    && $deleteAccount === 'refused' && ge_one('SELECT fullName FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptM])['fullName'] === 'Mo Tomorrow',
    json_encode([$keptLinks, $deleteAccount]));
// ⚖️ THE WHOLE MAP, so a new key cannot be added without somebody deciding
//    what its default should be. #687 added the eighth (`maxYears`) and this
//    check failed until the default was stated here - which is the check doing
//    its job, not getting in the way.
//
//    `maxYears` => '0' is the one that matters most: 0 means NO CEILING, and
//    the owner's decision of 31 October 2026 was that the ceiling is opt-in and
//    off by default, because this figure is a statutory retention period and
//    forcing it down could make a customer destroy records their own law
//    requires them to keep. A fresh installation must therefore cap nobody.
ge_ok('the installation-wide defaults are the cautious ones: no country, nothing confirmed, no hold, the narrower rule, and NO ceiling on the years',
    $givingSettings(null) === [
        GivingRetention::KEY_CONFIRMED => 'false', GivingRetention::KEY_CONFIRMED_ON => '', GivingRetention::KEY_COUNTRY => '',
        GivingRetention::KEY_HOLD => 'false', GivingRetention::KEY_MAX_YEARS => '0', GivingRetention::KEY_SCOPE => 'receipted',
        GivingRetention::KEY_YEAR_END => '', GivingRetention::KEY_YEARS => '',
    ], json_encode($givingSettings(null)));

// =============================================================================
ge_section('14', 'A run that stops part way, a cancelled request, envelopes in an open count, and the guards around them (fix round, 12 October 2026)');
// =============================================================================
// WHAT THIS SECTION HOLDS THE CODE TO. The independent check of 12 October
// 2026 found that a kept record made by a run that did not finish was never
// brought up to date, and that nothing checked the account had really been
// emptied before a name was cleared. The four rules that close it:
//
//   1. A kept name is cleared, and a donor is treated as erased, ONLY when
//      the account it points at has really been emptied.
//   2. The keep-until date is counted from the LATER of the date on the kept
//      row and the newest gift (or envelope in a count) still linked to the
//      donor at that organisation.
//   3. Every later run works the kept row out again, and never writes a
//      made-up name over a real one.
//   4. A request whose giving step has run cannot be cancelled. (The page's
//      part of that is checked in tools/erasure-pages-selftest.php.)
// Section 13 ended with two records at organisation 3 past their date and
// confirmed. The job is run once here to clear them, so that every "the job
// clears nothing" below is about this section's records and nothing else.
$leftOver = run_giving_identity_sweep();
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$catF = [];
foreach ([SITE_F1, SITE_F2, SITE_F3, SITE_F4] as $siteId) {
    ge_insert('tblSites', [], ['siteID' => $siteId, 'timezone' => 'Europe/London']);
    $catF[$siteId] = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => $siteId]));
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$keptAt   = static fn (int $siteId, int $donor): ?array => ge_one('SELECT * FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [$siteId, $donor]);
$accountF = static fn (int $id): array => ge_one('SELECT fullName, emailAddress, isActive FROM tblUsers WHERE userID = ?', 'i', [$id]);
$statusF  = static fn (int $requestId): string => (string) (ge_one('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [$requestId])['status'] ?? '');
$donorOf  = static fn (array $gift): ?int => (static fn (?array $row): ?int => $row === null || $row['donorID'] === null ? null : (int) $row['donorID'])(ge_row($gift));
// Stops the giving step at ONE organisation, so that the organisations before
// it are already dealt with when the run stops.
$stopAt = static function (int $siteId): void {
    ge_trigger('selftest_gdpr_stop_kept', 'CREATE TRIGGER `selftest_gdpr_stop_kept` BEFORE INSERT ON `tblGivingKeptDonors` FOR EACH ROW BEGIN '
        . 'IF NEW.siteID = ' . $siteId . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted by the self-test'; END IF; END");
};

// (a) THE CHECKER'S SCENARIO 3. Rita gives at two organisations. The run
//     deals with the first and stops at the second. Before it is run again a
//     standing-order gift arrives, in the NEXT financial year; a back-dated
//     gift from before her declaration is entered; and she changes her name
//     and the address on her declaration.
$yearEndDay = substr($ago(3), 5) === '02-29' ? $ago(4) : $ago(3);   // the financial year ended this day
ge_setting(SITE_F1, GivingRetention::KEY_YEAR_END, substr($yearEndDay, 5));
ge_setting(SITE_F1, GivingRetention::KEY_YEARS, '6');
ge_setting(SITE_F1, GivingRetention::KEY_CONFIRMED, 'true');
ge_setting(SITE_F1, GivingRetention::KEY_CONFIRMED_ON, $todayG1);
ge_setting(SITE_F1, GivingRetention::KEY_HOLD, 'true');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_R, 'Rita Rerun', 'rita.rerun@selftest.invalid');
$r = [];
$r['declaration'] = ge_declaration(SITE_F1, P_R, $ago(400), '8 Rita Road', 'RR8 8RR');
$r['giftOld']     = ge_gift(SITE_F1, P_R, $ago(500), 900, $catF[SITE_F1]);    // before the declaration: not kept
$r['giftOne']     = ge_gift(SITE_F1, P_R, $ago(10), 1000, $catF[SITE_F1]);    // kept, in the year that has just ended
$r['declTwo']     = ge_declaration(SITE_F2, P_R, $ago(100), '8 Rita Road', 'RR8 8RR');
$r['giftOther']   = ge_gift(SITE_F2, P_R, $ago(50), 1100, $catF[SITE_F2]);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_R, P_R, 'rita.rerun@selftest.invalid', 'Rita Rerun', 'processing');
ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [SITE_F1, REQ_R]);
$stopAt(SITE_F2);
$firstR = ge_execute(REQ_R, P_R);
ge_dropTrigger('selftest_gdpr_stop_kept');
$keptR1 = $keptAt(SITE_F1, P_R);
ge_ok('THE FIRST RUN STOPS AT THE SECOND ORGANISATION: the account still names her, the request is back at "pending review", and the first organisation is already dealt with (her name kept, counted from the gift of 10 days ago; the gift from before her declaration has lost its donor)',
    $firstR instanceof Throwable && $accountF(P_R) === ['fullName' => 'Rita Rerun', 'emailAddress' => 'rita.rerun@selftest.invalid', 'isActive' => 1]
    && $statusF(REQ_R) === 'pending_review' && $keptR1 !== null && $keptR1['fullName'] === 'Rita Rerun' && $keptR1['lastGiftDate'] === $ago(10)
    && (int) $keptR1['keptGiftCount'] === 1 && $keptR1['clearedAt'] === null && $donorOf($r['giftOld']) === null && $donorOf($r['giftOne']) === P_R
    && $keptAt(SITE_F2, P_R) === null && $donorOf($r['giftOther']) === P_R,
    $firstR instanceof Throwable ? json_encode([$accountF(P_R), $statusF(REQ_R), $keptR1]) : 'the run did not stop: ' . json_encode($firstR));
// Rule 1, between the runs: she is still a member.
ge_ok('BETWEEN THE RUNS SHE IS NOT AN ERASED DONOR: the giving code does not treat her as one, the clearing refuses her kept record because the account is not emptied, and the job does not count it as waiting, held or failed',
    Giving::isErasedDonor(SITE_F1, P_R) === false && GdprEraser::accountIsEmptied($mysqli, P_R) === false
    && GdprEraser::clearKeptGivingIdentity((int) $keptR1['keptDonorID']) === 'not-erased'
    && GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F1), SITE_F1, P_R, (string) $keptR1['lastGiftDate'])['accountEmptied'] === false,
    json_encode([Giving::isErasedDonor(SITE_F1, P_R), GdprEraser::clearKeptGivingIdentity((int) $keptR1['keptDonorID'])]));
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$r['giftNew']      = ge_gift(SITE_F1, P_R, $ago(1), 5000, $catF[SITE_F1]);    // kept, and in the NEW financial year
$r['giftBackdate'] = ge_gift(SITE_F1, P_R, $ago(450), 700, $catF[SITE_F1]);   // entered late, from before the declaration: not kept
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_q("UPDATE tblUsers SET fullName = 'Rita Rerun-Wed' WHERE userID = ?", 'i', [P_R]);
ge_q("UPDATE tblGiftAidDeclaration SET address = '9 New Road', postcode = 'NR9 9NR' WHERE declarationID = ?", 'i', [ge_id($r['declaration'])]);
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_R]);
$secondR = ge_execute(REQ_R, P_R);
$keptR2  = $keptAt(SITE_F1, P_R);
// Worked out HERE, not by the code under test. The gift of yesterday falls in
// the financial year that ends one year after the year end just gone; six
// years after that is seven years after the year end just gone. The first
// run's date was one year earlier, which is the fault.
$rightR  = $plusYears($yearEndDay, 7);
$stateR  = GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F1), SITE_F1, P_R, (string) ($keptR2['lastGiftDate'] ?? ''));
ge_ok('THE SECOND RUN WORKS THE KEPT RECORD OUT AGAIN (rule 3): it completes; the record now counts from the gift of YESTERDAY, with 2 kept gifts, so the name is kept until ' . $rightR . ' and not a year less',
    is_array($secondR) === true && $secondR['failed'] === 0 && $statusF(REQ_R) === 'completed'
    && $keptR2['lastGiftDate'] === $ago(1) && (int) $keptR2['keptGiftCount'] === 2 && (int) $keptR2['keptDonorID'] === (int) $keptR1['keptDonorID']
    && $stateR['keepUntil'] === $rightR && $stateR['keepUntil'] !== $plusYears($yearEndDay, 6) && $stateR['countedFromGift'] === $ago(1),
    $secondR instanceof Throwable ? $secondR->getMessage() : json_encode([$keptR2['lastGiftDate'], $keptR2['keptGiftCount'], $stateR]));
$lineR = array_values(array_filter(ge_audit(REQ_R), static fn (array $l): bool => $l['tableName'] === 'GivingRecords' && $l['recordKey'] === 'organisation #' . SITE_F1));
ge_ok('...the name was READ AGAIN from the account and the address from her declaration, as they are now (she had changed both), the back-dated gift that is not kept lost its donor, both kept gifts still carry her, and the line says the earlier run stopped before the account was emptied, and names nobody',
    $keptR2['fullName'] === 'Rita Rerun-Wed' && $keptR2['address'] === '9 New Road' && $keptR2['postcode'] === 'NR9 9NR'
    && $donorOf($r['giftBackdate']) === null && $donorOf($r['giftNew']) === P_R && $donorOf($r['giftOne']) === P_R
    && count($lineR) === 2 && $lineR[0]['action'] === 'retain' && $lineR[1]['action'] === 'retain'
    && str_contains((string) $lineR[1]['details'], 'were worked out again by this one')
    // 🔁 CHANGED BY #941's check rounds 1 and 2: the line said the name AND
    //    ADDRESS were read again from the account, when her address comes from
    //    her declaration ('9 New Road' was written there). The line no longer
    //    says where anything came from; it says what the row HOLDS, read back
    //    after the write.
    && str_contains((string) $lineR[1]['details'], 'The earlier run stopped before the account was emptied, so what is kept was worked out again from the account and the records as they are now.')
    && str_contains((string) $lineR[1]['details'], 'Kept on this record: the name and a home address.')
    && str_contains((string) $lineR[1]['details'], '1 other gift keeps the amount, date and method and no longer names the donor')
    && preg_match('/Rita|Rerun|New Road|Rita Road/', (string) $lineR[1]['details']) !== 1,
    json_encode([$keptR2, $lineR[1] ?? null]));
ge_ok('...and NOW she is an erased donor: the account is emptied, the giving code says so, the second organisation has its own kept record, and the clearing answers by the rule (a hold is on) instead of refusing',
    GdprEraser::accountIsEmptied($mysqli, P_R) === true && Giving::isErasedDonor(SITE_F1, P_R) === true && Giving::isErasedDonor(SITE_F2, P_R) === true
    && ($keptAt(SITE_F2, P_R)['fullName'] ?? '') === 'Rita Rerun-Wed' && GdprEraser::clearKeptGivingIdentity((int) $keptR2['keptDonorID']) === 'on-hold'
    && GdprEraser::verifyAuditChain(REQ_R) === true,
    json_encode([$accountF(P_R), GdprEraser::clearKeptGivingIdentity((int) $keptR2['keptDonorID'])]));

// (b) THE CHECKER'S SCENARIO 2. Stan's run stops at his second organisation
//     too. This time the request is CANCELLED and he carries on as a member.
//     (The page now refuses that cancel. It is done straight in the database
//     here, as the page did until 12 October 2026, because a database that
//     was upgraded with such a request already in it holds exactly this.)
foreach ([GivingRetention::KEY_YEARS => '6', GivingRetention::KEY_CONFIRMED => 'true', GivingRetention::KEY_CONFIRMED_ON => $todayG1,
    GivingRetention::KEY_HOLD => 'true', GivingRetention::KEY_YEAR_END => ''] as $key => $value) {
    ge_setting(SITE_F3, $key, $value);
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_ST, 'Stan Stopped', 'stan.stopped@selftest.invalid');
$st = [];
$st['declaration'] = ge_declaration(SITE_F3, P_ST, $ago(4000), '4 Stan Street', 'SS4 4SS');
$st['giftKept']    = ge_gift(SITE_F3, P_ST, $ago(3900), 1200, $catF[SITE_F3]);   // kept; over ten years old
$st['giftUnkept']  = ge_gift(SITE_F3, P_ST, $ago(4500), 1300, $catF[SITE_F3]);   // before the declaration: not kept
$st['declTwo']     = ge_declaration(SITE_F4, P_ST, $ago(100), '4 Stan Street', 'SS4 4SS');
$st['giftOther']   = ge_gift(SITE_F4, P_ST, $ago(50), 1400, $catF[SITE_F4]);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_ST, P_ST, 'stan.stopped@selftest.invalid', 'Stan Stopped', 'processing');
ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [SITE_F3, REQ_ST]);
$neverRun = GdprEraser::givingStepHasRun(REQ_ST);
$stopAt(SITE_F4);
$firstSt = ge_execute(REQ_ST, P_ST);
ge_dropTrigger('selftest_gdpr_stop_kept');
$keptSt  = $keptAt(SITE_F3, P_ST);
ge_ok('RULE 4, THE QUESTION THE CANCEL PAGE ASKS: before any run the giving step "has not run"; after a run that stopped with one organisation dealt with, it has (a gift there has already lost its donor, and nothing records which)',
    $neverRun === false && $firstSt instanceof Throwable && $statusF(REQ_ST) === 'pending_review' && GdprEraser::givingStepHasRun(REQ_ST) === true
    && $keptSt !== null && $keptSt['fullName'] === 'Stan Stopped' && $donorOf($st['giftUnkept']) === null && $accountF(P_ST)['fullName'] === 'Stan Stopped',
    json_encode([$neverRun, GdprEraser::givingStepHasRun(REQ_ST), $statusF(REQ_ST)]));
ge_q("UPDATE tblErasureRequest SET status = 'cancelled' WHERE requestID = ?", 'i', [REQ_ST]);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$st['giftNew'] = ge_gift(SITE_F3, P_ST, $ago(5), 7777, $catF[SITE_F3]);          // a NEW gift from a live member, under the same declaration
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
// He has also changed his name since. The kept record still holds the old one.
ge_q("UPDATE tblUsers SET fullName = 'Stan Carrieson' WHERE userID = ?", 'i', [P_ST]);
$claimSt = Giving::buildHmrcCsv(SITE_F3, $ago(30), $todayG1);
ge_ok('RULE 1, A LIVE MEMBER WITH A KEPT RECORD BESIDE HIM IS NOT AN ERASED DONOR (the checker\'s first probe): the giving code says he is not, and his new gift goes in the tax claim file under the name on his account NOW, not the older name on the kept record',
    Giving::isErasedDonor(SITE_F3, P_ST) === false && str_contains($claimSt, 'Stan,Carrieson') === true && str_contains($claimSt, 'Stan,Stopped') === false
    && str_contains($claimSt, '77.77') === true,
    json_encode([Giving::isErasedDonor(SITE_F3, P_ST), $claimSt]));
ge_setting(SITE_F3, GivingRetention::KEY_HOLD, 'false');
$stWas   = array_map('ge_row', $st);
$guardSt = GdprEraser::clearKeptGivingIdentity((int) $keptSt['keptDonorID']);
$sweepSt = run_giving_identity_sweep();
$stNow   = array_map('ge_row', $st);
ge_ok('RULE 1, NOTHING OF A LIVE MEMBER\'S IS CLEARED (the checker\'s second probe): confirmed, no hold, and a kept gift over ten years old, yet the clearing refuses because the account is not emptied; the job clears nothing; his gift of five days ago still carries him, his declaration keeps its address, and the kept record is as it was',
    $guardSt === 'not-erased' && $sweepSt['cleared'] === 0 && $sweepSt['failed'] === 0 && $stNow === $stWas && $donorOf($st['giftNew']) === P_ST
    && $stNow['declaration']['address'] === '4 Stan Street' && $keptAt(SITE_F3, P_ST) === $keptSt,
    json_encode([$guardSt, $sweepSt]));
// "EMPTIED" MEANS ALL THREE: switched off, the made-up name, the made-up
// address. An administrator can switch a member's account off without
// erasing anybody, so "switched off" alone must not count.
ge_q('UPDATE tblUsers SET isActive = 0 WHERE userID = ?', 'i', [P_ST]);
$offErased = Giving::isErasedDonor(SITE_F3, P_ST);
$offGuard  = GdprEraser::clearKeptGivingIdentity((int) $keptSt['keptDonorID']);
$offSweep  = run_giving_identity_sweep();
$offClaim  = Giving::buildHmrcCsv(SITE_F3, $ago(30), $todayG1);
ge_q('UPDATE tblUsers SET isActive = 1 WHERE userID = ?', 'i', [P_ST]);
// EACH OF THE THREE, ON ITS OWN (asked for by the narrow check of 12 October
// 2026: these were protected only by a test that read the source text). Three
// accounts that each miss exactly one of the three, and one that has all
// three. Only the last is an emptied account.
$madeUpName    = '[Deleted User]';
$madeUpAddress = 'deleted-' . P_ST . '@example.invalid';
$nearMisses    = [
    'switched off with the made-up name, but its own address'  => [0, $madeUpName, 'stan.stopped@selftest.invalid', false],
    'switched off with the made-up address, but its own name'  => [0, 'Stan Carrieson', $madeUpAddress, false],
    'the made-up name and address, but still switched ON'      => [1, $madeUpName, $madeUpAddress, false],
    'all three: switched off, made-up name, made-up address'   => [0, $madeUpName, $madeUpAddress, true],
];
$wrongAbout = [];
foreach ($nearMisses as $what => [$active, $name, $address, $isEmptied]) {
    ge_q('UPDATE tblUsers SET isActive = ?, fullName = ?, emailAddress = ? WHERE userID = ?', 'issi', [$active, $name, $address, P_ST]);
    $asked = [
        GdprEraser::accountIsEmptied($mysqli, P_ST),
        Giving::isErasedDonor(SITE_F3, P_ST),
        GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F3), SITE_F3, P_ST, (string) $keptSt['lastGiftDate'])['state'] !== 'not-erased',
    ];
    if ($asked !== [$isEmptied, $isEmptied, $isEmptied]) {
        $wrongAbout[] = $what . ' answered ' . json_encode($asked);
    }
}
ge_q("UPDATE tblUsers SET isActive = 1, fullName = 'Stan Carrieson', emailAddress = 'stan.stopped@selftest.invalid' WHERE userID = ?", 'i', [P_ST]);
ge_ok('RULE 1, EACH OF THE THREE PARTS OF "EMPTIED" COUNTS ON ITS OWN: an account that is switched off with the made-up name but its own address, one with the made-up address but its own name, and one with both made-up but still switched on are each NOT emptied; only all three together are. Asked three ways: the account question, the giving code, and the clearing guard',
    $wrongAbout === [] && array_map('ge_row', $st) === $stWas && $keptAt(SITE_F3, P_ST) === $keptSt, implode('; ', $wrongAbout));
ge_ok('RULE 1, AN ACCOUNT THAT IS ONLY SWITCHED OFF IS NOT AN EMPTIED ONE: with his account switched off and his name still on it, he is still not an erased donor, the clearing still refuses, the job clears nothing, his gifts and declaration are untouched, and the claim file still reads his name from his account',
    $offErased === false && $offGuard === 'not-erased' && $offSweep['cleared'] === 0 && array_map('ge_row', $st) === $stWas
    && GdprEraser::accountIsEmptied($mysqli, P_ST) === false && str_contains($offClaim, 'Stan,Carrieson') === true && $keptAt(SITE_F3, P_ST) === $keptSt,
    json_encode([$offErased, $offGuard, $offSweep]));
// He asks again later, and this request is run to its end.
ge_request(REQ_ST2, P_ST, 'stan.stopped@selftest.invalid', 'Stan Stopped', 'processing');
ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [SITE_F3, REQ_ST2]);
ge_setting(SITE_F3, GivingRetention::KEY_HOLD, 'true');
$laterSt  = ge_execute(REQ_ST2, P_ST);
ge_setting(SITE_F3, GivingRetention::KEY_HOLD, 'false');
$keptSt2  = $keptAt(SITE_F3, P_ST);
$keptStId = (int) $keptSt2['keptDonorID'];
// No financial year end at this organisation: one year after the gift, then
// six. Worked out here.
$rightSt  = $plusYears($ago(5), 7);
$stateSt  = GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F3), SITE_F3, P_ST, (string) $keptSt2['lastGiftDate']);
ge_ok('A LATER REQUEST OF HIS, RUN TO ITS END, brings the old kept record up to date (rule 3): it holds his name as it is now, counts from his gift of five days ago, with 2 kept gifts, is tied to the request that really erased him, and is not due until ' . $rightSt,
    is_array($laterSt) === true && $laterSt['failed'] === 0 && $statusF(REQ_ST2) === 'completed' && GdprEraser::accountIsEmptied($mysqli, P_ST) === true
    && $keptSt2['lastGiftDate'] === $ago(5) && (int) $keptSt2['keptGiftCount'] === 2 && (int) $keptSt2['erasureRequestID'] === REQ_ST2
    && $keptSt2['fullName'] === 'Stan Carrieson' && $stateSt['state'] === 'not-due' && $stateSt['keepUntil'] === $rightSt
    && run_giving_identity_sweep()['cleared'] === 0,
    $laterSt instanceof Throwable ? $laterSt->getMessage() : json_encode([$keptSt2, $stateSt]));
// RULE 2 ON ITS OWN. Put the date on the kept row back to the old gift, as a
// record made before this fix would have it. The gift of five days ago still
// carries the donor, so the date must still be counted from that gift.
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$ago(3900), $keptStId]);
$staleState = GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F3), SITE_F3, P_ST, $ago(3900));
$staleGuard = GdprEraser::clearKeptGivingIdentity($keptStId);
$staleSweep = run_giving_identity_sweep();
ge_ok('RULE 2, THE DATE IS COUNTED FROM THE LATER OF THE STORED DATE AND THE NEWEST GIFT STILL LINKED: with the kept row saying "last gift over ten years ago" and a gift of five days ago still carrying the donor, the record is NOT due, the clearing says so, and the job clears nothing',
    $staleState['state'] === 'not-due' && $staleState['keepUntil'] === $rightSt && $staleState['countedFromGift'] === $ago(5)
    && GivingRetention::stateFor(GivingRetention::ruleForSite(SITE_F3), $ago(3900))['state'] === 'due'
    && $staleGuard === 'not-due' && $staleSweep['cleared'] === 0 && $donorOf($st['giftNew']) === P_ST && $keptAt(SITE_F3, P_ST)['fullName'] === 'Stan Carrieson',
    json_encode([$staleState, $staleGuard, $staleSweep]));
// ...and the other way round: the stored date is the later one.
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$ago(3950), ge_id($st['giftNew'])]);
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$ago(5), $keptStId]);
$storedLater = GdprEraser::clearKeptGivingIdentity($keptStId);
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$ago(3900), $keptStId]);
$trailSt2    = count(ge_audit(REQ_ST2));
$trailSt1    = count(ge_audit(REQ_ST));
$dueSweep    = run_giving_identity_sweep();
$lastSt      = ge_audit(REQ_ST2)[count(ge_audit(REQ_ST2)) - 1];
ge_ok('...a LATER STORED date holds it back just the same; and once every gift and the stored date are old, the job clears it, with the line on the trail of the request that erased him (not the cancelled one), counted from the newest of them',
    $storedLater === 'not-due' && $dueSweep['cleared'] === 1 && $keptAt(SITE_F3, P_ST)['clearedAt'] !== null && $keptAt(SITE_F3, P_ST)['fullName'] === null
    && $donorOf($st['giftNew']) === null && $donorOf($st['giftKept']) === null
    && count(ge_audit(REQ_ST2)) === $trailSt2 + 1 && count(ge_audit(REQ_ST)) === $trailSt1 && $lastSt['action'] === 'anonymise'
    && str_contains((string) $lastSt['details'], 'last gift ' . GivingRetention::dateInWords($ago(3900)))
    && GdprEraser::verifyAuditChain(REQ_ST2) === true && GdprEraser::verifyAuditChain(REQ_ST) === true,
    json_encode([$storedLater, $dueSweep, $lastSt]));

// (c) A run that stops at its FIRST organisation has changed nothing, so the
//     question the cancel page asks is answered "no" and a cancel is safe.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_U, 'Una Untouched', 'una.untouched@selftest.invalid');
$u = ['declaration' => ge_declaration(SITE_F3, P_U, $ago(300), '5 Una Way', 'UN5 5UN'),
    'giftKept' => ge_gift(SITE_F3, P_U, $ago(20), 1500, $catF[SITE_F3]), 'giftUnkept' => ge_gift(SITE_F3, P_U, $ago(350), 1600, $catF[SITE_F3])];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_U, P_U, 'una.untouched@selftest.invalid', 'Una Untouched', 'processing');
$uWas = array_map('ge_row', $u);
$stopAt(SITE_F3);
$firstU = ge_execute(REQ_U, P_U);
ge_dropTrigger('selftest_gdpr_stop_kept');
ge_ok('A RUN THAT STOPS AT ITS FIRST ORGANISATION HAS CHANGED NOTHING: no kept record, both gifts still carry her (the one that would not be kept included), and the giving step "has not run", so this request may still be cancelled',
    $firstU instanceof Throwable && $statusF(REQ_U) === 'pending_review' && $keptAt(SITE_F3, P_U) === null && array_map('ge_row', $u) === $uWas
    && GdprEraser::givingStepHasRun(REQ_U) === false && GdprEraser::runHasChangedAnything(REQ_U) === false
    && $accountF(P_U)['fullName'] === 'Una Untouched',
    json_encode([$statusF(REQ_U), $keptAt(SITE_F3, P_U), GdprEraser::givingStepHasRun(REQ_U)]));

// (d) A DATABASE THAT HAS NOT HAD MIGRATION 209, and a person with no giving
//     records at all. The step used to meet the missing table only for a
//     donor, so anybody else's erasure carried on.
ge_user(P_V, 'Vic Nogifts', 'vic.nogifts@selftest.invalid');
ge_request(REQ_V, P_V, 'vic.nogifts@selftest.invalid', 'Vic Nogifts', 'processing');
$mysqli->query('RENAME TABLE `tblGivingKeptDonors` TO `selftest_hidden_kept_donors`');
$firstV = ge_execute(REQ_V, P_V);
$mysqli->query('RENAME TABLE `selftest_hidden_kept_donors` TO `tblGivingKeptDonors`');
$lineV   = ge_audit(REQ_V);
$statusV = $statusF(REQ_V);
$acctV   = $accountF(P_V);
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_V]);
$secondV = ge_execute(REQ_V, P_V);
ge_ok('WITHOUT THE KEPT-NAMES TABLE, EVERY ERASURE STOPS AT THE GIVING STEP, a person with no giving records included: one "failed" line that says to run the database upgrade, the account untouched, the request back at "pending review"; and once the table is there the same request completes',
    $firstV instanceof Throwable && str_contains($firstV->getMessage(), 'run the database upgrade, then run this request again')
    && count($lineV) === 1 && $lineV[0]['action'] === 'failed' && $lineV[0]['tableName'] === 'GivingRecords'
    && str_contains((string) $lineV[0]['details'], 'The database has not been upgraded for this version: run the database upgrade')
    && $statusV === 'pending_review' && $acctV === ['fullName' => 'Vic Nogifts', 'emailAddress' => 'vic.nogifts@selftest.invalid', 'isActive' => 1]
    && is_array($secondV) === true && $secondV['failed'] === 0 && $statusF(REQ_V) === 'completed' && GdprEraser::accountIsEmptied($mysqli, P_V) === true,
    $firstV instanceof Throwable ? json_encode([$firstV->getMessage(), $lineV, $statusV, $secondV instanceof Throwable ? $secondV->getMessage() : $secondV]) : 'the run did not stop');

// (e) ENVELOPES IN A COUNT. An envelope in a count that is not yet closed
//     becomes a gift when the count is closed. If it had lost its giver, that
//     gift would have no donor and would drop out of the tax claim.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_W, 'Wim Envelope', 'wim.envelope@selftest.invalid');
$w = ['declaration' => ge_declaration(SITE_F3, P_W, $ago(300), '6 Wim Walk', 'WW6 6WW'), 'gift' => ge_gift(SITE_F3, P_W, $ago(20), 1700, $catF[SITE_F3])];
// A statement the organisation issued him, with its file: section (f) needs
// a kept FILE, because files are deleted before the database is changed.
$issuedW        = ge_statement(SITE_F3, P_W, $ago(40), $ago(10), 'wim.envelope@selftest.invalid');
$w['statement'] = $issuedW['ref'];
$count = static fn (int $siteId, string $date, string $state): int => ge_id(ge_insert('tblCountSessions', [], [
    'siteID' => $siteId, 'serviceDate' => $date, 'categoryID' => $catF[$siteId], 'status' => $state,
]));
$envelope = static fn (int $session, string $amount): array => ge_insert('tblCountEnvelopes', ['giverID' => P_W], [
    'countSessionID' => $session, 'giverName' => null, 'amount' => $amount, 'method' => 'cash',
]);
$env = [
    'openKept'    => $envelope($count(SITE_F3, $ago(2), 'counting'), '20.00'),     // open, and covered by his declaration: KEPT
    'closed'      => $envelope($count(SITE_F3, $ago(30), 'closed'), '21.00'),      // closed: its gift already exists
    'openBefore'  => $envelope($count(SITE_F3, $ago(400), 'open'), '22.00'),       // open, but from before his declaration
    'openNoRule'  => $envelope($count(SITE_F4, $ago(3), 'discrepancy'), '23.00'),  // open, at an organisation where nothing of his is kept
];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_W, P_W, 'wim.envelope@selftest.invalid', 'Wim Envelope', 'processing');
ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [SITE_F3, REQ_W]);
ge_setting(SITE_F3, GivingRetention::KEY_HOLD, 'true');
$envWas  = array_map('ge_row', $env);
$resultW = ge_execute(REQ_W, P_W);
$envNow  = array_map('ge_row', $env);
$keptW   = $keptAt(SITE_F3, P_W);
$linesW  = ge_audit(REQ_W);
$siteW   = array_values(array_filter($linesW, static fn (array $l): bool => $l['tableName'] === 'GivingRecords'));
$envW    = array_values(array_filter($linesW, static fn (array $l): bool => $l['tableName'] === 'CountEnvelopes'));
ge_ok('AN ENVELOPE IN A COUNT THAT IS NOT YET CLOSED KEEPS ITS GIVER when the gift it becomes will be a kept gift; a closed count\'s envelope, one from before the declaration, and one at an organisation that keeps nothing of his all lose theirs; every envelope keeps its amount',
    is_array($resultW) === true && $resultW['failed'] === 0 && (int) $envNow['openKept']['giverID'] === P_W && ge_same($envWas['openKept'], $envNow['openKept']) === true
    && $envNow['closed']['giverID'] === null && $envNow['openBefore']['giverID'] === null && $envNow['openNoRule']['giverID'] === null
    && ge_same($envWas['closed'], $envNow['closed'], ['giverID', 'giverName']) === true && $envNow['openNoRule']['amount'] === '23.00',
    $resultW instanceof Throwable ? $resultW->getMessage() : json_encode(array_map(static fn (?array $e): mixed => $e['giverID'] ?? null, $envNow)));
ge_ok('...the kept record counts from the envelope\'s service date when that is later than his last gift, and the trail says so: the organisation\'s line names the envelope, the other organisation\'s line says nothing is kept there, and one envelope line gives "3 rows" and the one kept',
    $keptW !== null && $keptW['lastGiftDate'] === $ago(2) && (int) $keptW['keptGiftCount'] === 1 && $keptAt(SITE_F4, P_W) === null
    && count($siteW) === 2 && $siteW[0]['recordKey'] === 'organisation #' . SITE_F3 && $siteW[0]['action'] === 'retain'
    && str_contains((string) $siteW[0]['details'], '1 gift, 1 tax declaration, 1 giving statement and 1 envelope in a count that is not yet closed keep the donor\'s details on this record until')
    && $siteW[1]['recordKey'] === 'organisation #' . SITE_F4 && $siteW[1]['action'] === 'anonymise'
    && count($envW) === 1 && $envW[0]['action'] === 'anonymise' && $envW[0]['recordKey'] === '3 rows'
    && str_contains((string) $envW[0]['details'], '1 envelope(s) in a count that is not yet closed keep the giver')
    && preg_match('/Wim|Wim Walk/', (string) $siteW[0]['details'] . (string) $envW[0]['details']) !== 1,
    json_encode([$keptW['lastGiftDate'] ?? null, $siteW, $envW]));
// The count is closed: the portal makes a gift from the envelope, for the
// giver on it, dated the service date.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$w['fromEnvelope'] = ge_gift(SITE_F3, P_W, $ago(2), 2000, $catF[SITE_F3]);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$claimW = Giving::buildHmrcCsv(SITE_F3, $ago(10), $todayG1);
ge_ok('...so when the count is closed, the gift made from that envelope is in the tax claim file under the KEPT name and address, which is the whole point of keeping the giver',
    str_contains($claimW, 'Wim,Envelope,"6 Wim Walk"') === true || str_contains($claimW, 'Wim,Envelope,6 Wim Walk') === true,
    $claimW);

// (f) NOTHING IS CLEARED WITH NOWHERE TO WRITE THAT IT WAS DONE, and when it
//     is cleared the envelope's giver goes with the rest. Everything of his is
//     made old, so that the record is due.
ge_q('UPDATE tblGiftAidDeclaration SET validFrom = ? WHERE declarationID = ?', 'si', ['2001-01-01', ge_id($w['declaration'])]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE siteID = ? AND donorID = ?', 'sii', [$ago(3000), SITE_F3, P_W]);
ge_q('UPDATE tblCountSessions SET serviceDate = ? WHERE countSessionID = ?', 'si', [$ago(3000), (int) $envNow['openKept']['countSessionID']]);
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$ago(3000), (int) $keptW['keptDonorID']]);
ge_setting(SITE_F3, GivingRetention::KEY_HOLD, 'false');
// The erasure request has gone (the database empties the link when a request
// row is deleted). Set here by hand, to leave the request's trail in place
// for the second half.
ge_q('UPDATE tblGivingKeptDonors SET erasureRequestID = NULL WHERE keptDonorID = ?', 'i', [(int) $keptW['keptDonorID']]);
$trailW   = count(ge_audit(REQ_W));
$allAudit = (int) ge_one('SELECT COUNT(*) AS n FROM tblErasureAudit')['n'];
$wWas     = array_map('ge_row', $w);
$noTrail  = GdprEraser::clearKeptGivingIdentity((int) $keptW['keptDonorID']);
$sweepNo  = run_giving_identity_sweep();
ge_ok('A RECORD THAT IS DUE BUT HAS NO REQUEST LEFT TO WRITE THE LINE ON IS NOT CLEARED: the clearing answers "failed", the job counts it as failed and clears nothing, no audit line is written anywhere, and the name, the gifts, the declaration, the envelope\'s giver AND THE KEPT STATEMENT FILE are all as they were',
    GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F3), SITE_F3, P_W, $ago(3000))['state'] === 'due'
    && $noTrail === 'failed' && $sweepNo['cleared'] === 0 && $sweepNo['failed'] === 1
    && (int) ge_one('SELECT COUNT(*) AS n FROM tblErasureAudit')['n'] === $allAudit && array_map('ge_row', $w) === $wWas
    && $keptAt(SITE_F3, P_W)['fullName'] === 'Wim Envelope' && $keptAt(SITE_F3, P_W)['clearedAt'] === null
    && (int) ge_row($env['openKept'])['giverID'] === P_W
    // The file is the part only this guard protects: files are deleted
    // before the database is changed, so without the guard the file would be
    // gone by the time the audit line was refused.
    && is_file($issuedW['file']) === true && file_get_contents($issuedW['file']) === 'made-up statement for ' . P_W,
    json_encode([$noTrail, $sweepNo, $keptAt(SITE_F3, P_W), is_file($issuedW['file'])]));
ge_q('UPDATE tblGivingKeptDonors SET erasureRequestID = ? WHERE keptDonorID = ?', 'ii', [REQ_W, (int) $keptW['keptDonorID']]);
$sweepW = run_giving_identity_sweep();
ge_ok('...with the request back, the job clears it, writes the one line, and THE ENVELOPE\'S GIVER GOES WITH THE NAME, the address and the gifts; the envelope keeps its amount',
    $sweepW['cleared'] === 1 && $sweepW['failed'] === 0 && count(ge_audit(REQ_W)) === $trailW + 1 && $keptAt(SITE_F3, P_W)['fullName'] === null
    && $keptAt(SITE_F3, P_W)['clearedAt'] !== null && ge_row($env['openKept'])['giverID'] === null && ge_row($env['openKept'])['amount'] === '20.00'
    && $donorOf($w['gift']) === null && $donorOf($w['fromEnvelope']) === null && ge_row($w['declaration'])['address'] === null
    && is_file($issuedW['file']) === false && GdprEraser::verifyAuditChain(REQ_W) === true,
    json_encode([$sweepW, ge_row($env['openKept'])]));

// (g) THE TWO HOLDS ARE TWO SWITCHES. An installation-wide hold holds every
//     organisation. The page used to show it as the organisation's own tick,
//     so pressing Save switched the organisation's own hold on, and it stayed
//     on after the installation-wide one was lifted.
ge_q("UPDATE tblSettings SET settingValue = 'true' WHERE settingKey = ? AND siteID IS NULL", 's', [GivingRetention::KEY_HOLD]);
$heldRule = GivingRetention::ruleForSite(SITE_F3);
// What the page now posts for an administrator who touched nothing: the
// organisation's own box as the page shows it, which is its OWN hold.
$asShown  = $form(['years' => '6', 'confirmed' => '1', 'hold' => $heldRule['holdOwn'] === true ? '1' : '']);
$savedH   = GivingRetention::saveForSite($mysqli, SITE_F3, $asShown);
$ownAfter = $givingSettings(SITE_F3)[GivingRetention::KEY_HOLD] ?? '(no row)';
ge_q("UPDATE tblSettings SET settingValue = 'false' WHERE settingKey = ? AND siteID IS NULL", 's', [GivingRetention::KEY_HOLD]);
$liftedRule = GivingRetention::ruleForSite(SITE_F3);
ge_ok('AN INSTALLATION-WIDE HOLD IS SHOWN APART FROM THE ORGANISATION\'S OWN, AND A SAVE DOES NOT TURN ONE INTO THE OTHER: held (true) with the organisation\'s own hold off and the installation-wide one on; saving what the page shows leaves the organisation\'s own hold off, records no change to it, and once the installation-wide hold is lifted the organisation is not held',
    $heldRule['hold'] === true && $heldRule['holdOwn'] === false && $heldRule['holdEverybody'] === true
    && $savedH['saved'] === true && $ownAfter === 'false' && preg_match('/hold/i', json_encode($savedH['changes'])) !== 1
    && $liftedRule['hold'] === false && $liftedRule['holdOwn'] === false && $liftedRule['holdEverybody'] === false,
    json_encode([$heldRule['hold'], $heldRule['holdOwn'], $heldRule['holdEverybody'], $savedH, $ownAfter, $liftedRule['hold']]));

// (h) THE GENERAL SETTINGS EDITOR MAY NOT CHANGE THESE ROWS. It has no
//     un-tick and no second tick. (The pages that ask this are checked in
//     tools/erasure-pages-selftest.php; this is the question itself.)
$lockedKeys = [GivingRetention::KEY_COUNTRY, GivingRetention::KEY_SCOPE, GivingRetention::KEY_YEARS, GivingRetention::KEY_CONFIRMED,
    GivingRetention::KEY_CONFIRMED_ON, GivingRetention::KEY_YEAR_END, GivingRetention::KEY_HOLD];
$open = [];
foreach ($lockedKeys as $key) {
    foreach ([[false, false], [false, true], [true, false], [true, true]] as [$portalWide, $globalAdmin]) {
        $mayEdit = $key === GivingRetention::KEY_HOLD && $portalWide === true && $globalAdmin === true;
        if (GivingRetention::lockedInGeneralEditor($key, $portalWide, $globalAdmin) === $mayEdit) {
            $open[] = $key . ' ' . json_encode([$portalWide, $globalAdmin]);
        }
    }
}
ge_ok('THE SEVEN GIVING-RECORDS SETTINGS THIS CHECK LISTS ARE LOCKED IN THE GENERAL SETTINGS EDITOR (the eighth, the #687 ceiling, is covered over real HTTP by erasure-pages-selftest.php), an organisation\'s own row and the installation-wide one alike, whatever the capitals; the one row left open is the installation-wide hold, for a global administrator; and no other setting is locked',
    $open === [] && count($lockedKeys) === 7 && GivingRetention::lockedInGeneralEditor('GIVING.Retention.Confirmed', false, true) === true
    && GivingRetention::lockedInGeneralEditor('giving.retention.somethingNew', true, true) === true
    && GivingRetention::lockedInGeneralEditor('giving.statement.footer', false, false) === false
    && GivingRetention::lockedInGeneralEditor('org.address.countryCode', true, true) === false
    && str_contains(GivingRetention::LOCKED_MESSAGE, 'Giving records') === true,
    implode('; ', $open));

// =============================================================================
ge_section('15', 'A run that stops AFTER the account is emptied, the clearing under a lock, and a cancel after any change (second fix round, 12 October 2026)');
// =============================================================================
// THE FACT THIS SECTION RESTS ON: the table walk empties the account about
// half way through a run, not at its end. So a run can stop with the account
// emptied and the request unfinished. The narrow check of 12 October 2026
// found that the first fix round had not allowed for that.
$walk      = GdprEraser::catalogue();
$accountAt = null;
foreach ($walk as $at => $instruction) {
    if ((string) $instruction['table'] === 'tblUsers' && (string) $instruction['action'] === 'anonymise') {
        $accountAt = $at;
    }
}
// The first table the walk reaches AFTER the account, and nowhere before it:
// a run made to stop at that table's audit line has emptied the account.
$stopTable = '';
if ($accountAt !== null) {
    $before = array_map(static fn (array $i): string => (string) $i['table'], array_slice($walk, 0, $accountAt + 1));
    foreach (array_slice($walk, $accountAt + 1) as $instruction) {
        if (in_array((string) $instruction['table'], $before, true) === false) {
            $stopTable = (string) $instruction['table'];
            break;
        }
    }
}
ge_ok('THE ACCOUNT IS NOT EMPTIED LAST: the walk reaches it at instruction ' . (($accountAt ?? -1) + 1) . ' of ' . count($walk) . ', with instructions and four more steps still to come (so a run can stop with the account emptied and the request unfinished)',
    $accountAt !== null && $accountAt < count($walk) - 10 && $stopTable !== '', json_encode([$accountAt, count($walk), $stopTable]));
// Stops ONE request's run at the audit line of one table. A step whose line
// cannot be written is undone and the run stops (section 7).
$stopAtLine = static function (int $requestId, string $table): void {
    ge_trigger('selftest_gdpr_stop_line', 'CREATE TRIGGER `selftest_gdpr_stop_line` BEFORE INSERT ON `tblErasureAudit` FOR EACH ROW BEGIN '
        . 'IF NEW.requestID = ' . $requestId . " AND NEW.tableName = '" . $table . "' THEN SIGNAL SQLSTATE '45000' "
        . "SET MESSAGE_TEXT = 'planted by the self-test'; END IF; END");
};

// (a) THE CHECKER'S SCENARIO E3. An organisation keeps EVERY gift, six years,
//     confirmed, with a HOLD on (an audit is open). Will has no tax
//     declaration. His run empties his account and then stops. Wendy, the
//     control, is erased to the end under the same rule. Nell gives at
//     organisation 8, which keeps only tax gifts; her run stops the same way.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_F5, 'timezone' => 'Europe/London']);
$catF[SITE_F5] = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_F5]));
ge_user(P_WW, 'Will Wide', 'will.wide@selftest.invalid');
ge_user(P_WD, 'Wendy Done', 'wendy.done@selftest.invalid');
ge_user(P_NN, 'Nell Nothing', 'nell.nothing@selftest.invalid');
$ww = ['giftOne' => ge_gift(SITE_F5, P_WW, $ago(30), 1100, $catF[SITE_F5]), 'giftTwo' => ge_gift(SITE_F5, P_WW, $ago(20), 1200, $catF[SITE_F5])];
$wd = ['gift' => ge_gift(SITE_F5, P_WD, $ago(30), 1300, $catF[SITE_F5])];
$nn = ['declaration' => ge_declaration(SITE_F3, P_NN, $ago(300), '7 Nell Nook', 'NN7 7NN'), 'gift' => ge_gift(SITE_F3, P_NN, $ago(40), 1400, $catF[SITE_F3])];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
// A statement Wendy made for herself. At an "every gift" organisation it is
// kept at erasure; it is the kept FILE that part (b) watches.
$fileWd = ge_file('_uploads/giving/statements/' . SITE_F5 . '/statement-' . P_WD . '-' . $ago(60) . '_' . $ago(10) . '.pdf', 'made-up statement for the race');
foreach ([GivingRetention::KEY_COUNTRY => '', GivingRetention::KEY_SCOPE => GivingRetention::SCOPE_ALL, GivingRetention::KEY_YEARS => '6',
    GivingRetention::KEY_YEAR_END => '', GivingRetention::KEY_CONFIRMED => 'true', GivingRetention::KEY_CONFIRMED_ON => $todayG1,
    GivingRetention::KEY_HOLD => 'true'] as $key => $value) {
    ge_setting(SITE_F5, $key, $value);
}
foreach ([[REQ_WW, P_WW, 'will.wide', 'Will Wide'], [REQ_WD, P_WD, 'wendy.done', 'Wendy Done'], [REQ_NN, P_NN, 'nell.nothing', 'Nell Nothing']] as [$requestId, $person, $mail, $name]) {
    ge_request($requestId, $person, $mail . '@selftest.invalid', $name, 'processing');
    ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [$person === P_NN ? SITE_F3 : SITE_F5, $requestId]);
}
$doneWd = ge_execute(REQ_WD, P_WD);
$stopAtLine(REQ_WW, $stopTable);
$firstWw = ge_execute(REQ_WW, P_WW);
$stopAtLine(REQ_NN, $stopTable);
$firstNn = ge_execute(REQ_NN, P_NN);
ge_dropTrigger('selftest_gdpr_stop_line');
$keptWw1 = $keptAt(SITE_F5, P_WW);
$keptWd1 = $keptAt(SITE_F5, P_WD);
ge_ok('SET-UP, a run that stops just after the account is emptied: his account is emptied, his request is back at "pending review", his name is kept under the "every gift" rule with both gifts still his; the control\'s erasure is complete and her name is kept the same way',
    $firstWw instanceof Throwable && GdprEraser::accountIsEmptied($mysqli, P_WW) === true && $statusF(REQ_WW) === 'pending_review'
    && $keptWw1 !== null && $keptWw1['fullName'] === 'Will Wide' && $keptWw1['scope'] === 'all' && $keptWw1['clearedAt'] === null
    && $keptWw1['lastGiftDate'] === $ago(20) && (int) $keptWw1['keptGiftCount'] === 2 && $donorOf($ww['giftOne']) === P_WW && $donorOf($ww['giftTwo']) === P_WW
    && is_array($doneWd) === true && $doneWd['failed'] === 0 && $statusF(REQ_WD) === 'completed' && $keptWd1['fullName'] === 'Wendy Done'
    && $firstNn instanceof Throwable && GdprEraser::accountIsEmptied($mysqli, P_NN) === true && $keptAt(SITE_F3, P_NN)['fullName'] === 'Nell Nothing'
    && $keptAt(SITE_F3, P_NN)['scope'] === 'receipted' && $donorOf($nn['gift']) === P_NN,
    json_encode([$firstWw instanceof Throwable ? $firstWw->getMessage() : $firstWw, $keptWw1, $statusF(REQ_WW)]));
// An administrator narrows "which gifts" on the Giving records page. The
// hold stays on.
$narrowed = GivingRetention::saveForSite($mysqli, SITE_F5, $form(['scope' => 'receipted', 'years' => '6', 'confirmed' => '1', 'hold' => '1']));
$ruleF5   = GivingRetention::ruleForSite(SITE_F5);
// Two more things happen before the request is run again. The date on Will's
// newest gift is corrected to five days EARLIER. And Nell's tax declaration,
// the only thing that made her gift a kept one, is deleted (entered by
// mistake, say). By the rule stored on her record nothing is kept any more.
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$ago(25), ge_id($ww['giftTwo'])]);
ge_q('DELETE FROM tblGiftAidDeclaration WHERE declarationID = ?', 'i', [ge_id($nn['declaration'])]);
$sweepHeld = run_giving_identity_sweep();
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID IN (?, ?)", 'ii', [REQ_WW, REQ_NN]);
$secondWw = ge_execute(REQ_WW, P_WW);
$secondNn = ge_execute(REQ_NN, P_NN);
$keptWw2  = $keptAt(SITE_F5, P_WW);
$lineWw   = array_values(array_filter(ge_audit(REQ_WW), static fn (array $l): bool => $l['tableName'] === 'GivingRecords'));
ge_ok('THE CHECKER\'S E3, RUN AGAIN AFTER "WHICH GIFTS" WAS NARROWED: the rule saved and is now "tax gifts only" with the hold still on; the request completes; and his kept name, BOTH his gifts and the rule stored on his record ("every gift") are exactly as the earlier run left them, like the control donor whose erasure had finished',
    $narrowed['saved'] === true && $ruleF5['scope'] === 'receipted' && $ruleF5['hold'] === true && $sweepHeld['cleared'] === 0
    && is_array($secondWw) === true && $secondWw['failed'] === 0 && $statusF(REQ_WW) === 'completed'
    && $keptWw2['fullName'] === 'Will Wide' && $keptWw2['clearedAt'] === null && $keptWw2['scope'] === 'all' && (int) $keptWw2['keptGiftCount'] === 2
    && $donorOf($ww['giftOne']) === P_WW && $donorOf($ww['giftTwo']) === P_WW
    && $keptAt(SITE_F5, P_WD) === $keptWd1 && $donorOf($wd['gift']) === P_WD,
    json_encode([$secondWw instanceof Throwable ? $secondWw->getMessage() : $secondWw, $keptWw2, $donorOf($ww['giftOne']), $donorOf($ww['giftTwo'])]));
ge_ok('...and the trail says so: the later run\'s line says the rule used is the one in force when the name was kept, that what was kept was not overwritten, and that a hold is on; it names nobody',
    count($lineWw) === 2 && $lineWw[1]['action'] === 'retain'
    && str_contains((string) $lineWw[1]['details'], 'this organisation keeps the donor\'s name on every gift')
    && str_contains((string) $lineWw[1]['details'], 'That is the rule that was in force when the name was kept')
    // 🔁 #941 check round 2: the line says what the earlier run kept was
    //    left as it is, and the row's contents are read back, not described.
    && str_contains((string) $lineWw[1]['details'], 'what the earlier run kept was left as it is: nothing was overwritten')
    && str_contains((string) $lineWw[1]['details'], 'A hold is switched on') && preg_match('/Will|Wide/', (string) $lineWw[1]['details']) !== 1
    && GdprEraser::verifyAuditChain(REQ_WW) === true,
    json_encode($lineWw[1] ?? null));
ge_ok('THE DATE ON A KEPT RECORD IS NEVER MOVED EARLIER by a later run: his newest gift was re-dated five days earlier between the runs, and the record still counts from the date the earlier run recorded',
    $keptWw2['lastGiftDate'] === $ago(20) && ge_row($ww['giftTwo'])['donatedAt'] === $ago(25)
    && str_contains((string) ($lineWw[1]['details'] ?? ''), 'the date recorded by the earlier run, ' . GivingRetention::dateInWords($ago(20))),
    json_encode([$keptWw2['lastGiftDate'], $lineWw[1]['details'] ?? null]));
$keptNn  = $keptAt(SITE_F3, P_NN);
$lineNn  = array_values(array_filter(ge_audit(REQ_NN), static fn (array $l): bool => $l['tableName'] === 'GivingRecords'));
ge_ok('A LATER RUN NEVER EMPTIES A KEPT NAME ITSELF, even when nothing has to be kept any more: her declaration is gone, so by the rule stored on her record her gift is not a kept one and loses its donor; the request completes; and her name and address are still kept, not stamped as cleared, with the date the earlier run recorded; the line says they are left for the retention job',
    is_array($secondNn) === true && $secondNn['failed'] === 0 && $statusF(REQ_NN) === 'completed'
    && $keptNn['fullName'] === 'Nell Nothing' && $keptNn['address'] === '7 Nell Nook' && $keptNn['clearedAt'] === null && $keptNn['scope'] === 'receipted'
    && $keptNn['lastGiftDate'] === $ago(40) && (int) $keptNn['keptGiftCount'] === 0
    && $donorOf($nn['gift']) === null && count($lineNn) === 2 && $lineNn[1]['action'] === 'retain'
    && str_contains((string) $lineNn[1]['details'], 'Nothing there now keeps this donor\'s name')
    // 🔁 #941 check round 2: "what the earlier run kept ... only the retention
    //    job removes it" (it no longer claims a name AND an address).
    && str_contains((string) $lineNn[1]['details'], 'only the retention job removes it')
    && preg_match('/Nell|Nook/', (string) $lineNn[1]['details']) !== 1
    && run_giving_identity_sweep()['cleared'] === 0 && $keptAt(SITE_F3, P_NN)['fullName'] === 'Nell Nothing',
    json_encode([$secondNn instanceof Throwable ? $secondNn->getMessage() : $secondNn, $keptNn, $lineNn[1] ?? null]));

// (a2) THE CHECKER'S C3 ATTACK, the mirror of E3. The organisation keeps TAX
//      GIFTS ONLY when Pat's run stops just after his account is emptied.
//      It then WIDENS its rule to "every gift". After that a gift from after
//      his declaration ended is matched to his number, and so is an envelope
//      in a count that is not yet closed. Quin, the control, was erased to
//      the end under the narrower rule; nothing runs for her again.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_F6, 'timezone' => 'Europe/London']);
$catF[SITE_F6] = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_F6]));
$c3 = [];
foreach ([P_PS => ['Pat Stored', 'pat.stored'], P_QC => ['Quin Control', 'quin.control']] as $person => [$name, $mail]) {
    ge_user($person, $name, $mail . '@selftest.invalid');
    $c3[$person] = [
        'declaration' => ge_declaration(SITE_F6, $person, $ago(400), '8 Declared Road', 'ST8 8ST'),
        'covered'     => ge_gift(SITE_F6, $person, $ago(30), 2100, $catF[SITE_F6]),   // inside the declaration: kept
        'before'      => ge_gift(SITE_F6, $person, $ago(500), 2200, $catF[SITE_F6]),  // before it: not kept under "tax gifts only"
    ];
    // The declaration ENDED fifteen days ago.
    ge_q('UPDATE tblGiftAidDeclaration SET validTo = ? WHERE declarationID = ?', 'si', [$ago(15), ge_id($c3[$person]['declaration'])]);
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
foreach ([GivingRetention::KEY_COUNTRY => '', GivingRetention::KEY_SCOPE => GivingRetention::SCOPE_RECEIPTED, GivingRetention::KEY_YEARS => '6',
    GivingRetention::KEY_YEAR_END => '', GivingRetention::KEY_CONFIRMED => 'true', GivingRetention::KEY_CONFIRMED_ON => $todayG1,
    GivingRetention::KEY_HOLD => 'true'] as $key => $value) {
    ge_setting(SITE_F6, $key, $value);
}
foreach ([[REQ_PS, P_PS, 'pat.stored', 'Pat Stored'], [REQ_QC, P_QC, 'quin.control', 'Quin Control']] as [$requestId, $person, $mail, $name]) {
    ge_request($requestId, $person, $mail . '@selftest.invalid', $name, 'processing');
    ge_q('UPDATE tblErasureRequest SET siteID = ? WHERE requestID = ?', 'ii', [SITE_F6, $requestId]);
}
$doneQc = ge_execute(REQ_QC, P_QC);
$stopAtLine(REQ_PS, $stopTable);
$firstPs = ge_execute(REQ_PS, P_PS);
ge_dropTrigger('selftest_gdpr_stop_line');
$keptPs1 = $keptAt(SITE_F6, P_PS);
ge_ok('SET-UP FOR THE MIRROR: his account is emptied and his request unfinished; his name is kept under the STORED rule "tax gifts only" with one kept gift; the gift from before his declaration has lost him; the control is completed the same way',
    $firstPs instanceof Throwable && GdprEraser::accountIsEmptied($mysqli, P_PS) === true && $statusF(REQ_PS) === 'pending_review'
    && $keptPs1 !== null && $keptPs1['fullName'] === 'Pat Stored' && $keptPs1['scope'] === 'receipted' && (int) $keptPs1['keptGiftCount'] === 1
    && $donorOf($c3[P_PS]['covered']) === P_PS && $donorOf($c3[P_PS]['before']) === null
    && is_array($doneQc) === true && $doneQc['failed'] === 0 && $keptAt(SITE_F6, P_QC)['fullName'] === 'Quin Control' && $donorOf($c3[P_QC]['before']) === null,
    json_encode([$firstPs instanceof Throwable ? $firstPs->getMessage() : $firstPs, $keptPs1]));
$widened = GivingRetention::saveForSite($mysqli, SITE_F6, $form(['scope' => 'all', 'years' => '6', 'confirmed' => '1', 'hold' => '1']));
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ([P_PS, P_QC] as $person) {
    $c3[$person]['lateUncovered'] = ge_gift(SITE_F6, $person, $ago(5), 5500, $catF[SITE_F6]);   // after the declaration ended
    $c3[$person]['lateCovered']   = ge_gift(SITE_F6, $person, $ago(20), 2300, $catF[SITE_F6]);  // inside it
}
$openCountPs = ge_id(ge_insert('tblCountSessions', [], ['siteID' => SITE_F6, 'serviceDate' => $ago(4), 'categoryID' => $catF[SITE_F6], 'status' => 'counting']));
$envelopePs  = ge_insert('tblCountEnvelopes', ['giverID' => P_PS], ['countSessionID' => $openCountPs, 'giverName' => null, 'amount' => '31.00', 'method' => 'cash']);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_q("UPDATE tblErasureRequest SET status = 'processing' WHERE requestID = ?", 'i', [REQ_PS]);
$secondPs = ge_execute(REQ_PS, P_PS);
$keptPs2  = $keptAt(SITE_F6, P_PS);
$linePs   = array_values(array_filter(ge_audit(REQ_PS), static fn (array $l): bool => $l['tableName'] === 'GivingRecords'));
ge_ok('THE CHECKER\'S C3, RUN AGAIN AFTER "WHICH GIFTS" WAS WIDENED: beside an emptied account the WIDER of the stored rule and today\'s sorts the gifts, so the gift from after his declaration ended KEEPS HIM, exactly like the control donor\'s same gift; the two gifts the stored rule keeps still carry him; his name and address are untouched; and the rule recorded with his name is still "tax gifts only"',
    $widened['saved'] === true && GivingRetention::ruleForSite(SITE_F6)['scope'] === 'all'
    && is_array($secondPs) === true && $secondPs['failed'] === 0 && $statusF(REQ_PS) === 'completed'
    && $donorOf($c3[P_PS]['lateUncovered']) === P_PS && $donorOf($c3[P_QC]['lateUncovered']) === P_QC
    && $donorOf($c3[P_PS]['covered']) === P_PS && $donorOf($c3[P_PS]['lateCovered']) === P_PS && $donorOf($c3[P_PS]['before']) === null
    && $keptPs2['fullName'] === 'Pat Stored' && $keptPs2['address'] === '8 Declared Road' && $keptPs2['clearedAt'] === null
    && $keptPs2['scope'] === 'receipted' && (int) $keptPs2['keptGiftCount'] === 3
    && count($linePs) === 2 && str_contains((string) $linePs[1]['details'], 'this organisation keeps the donor\'s name on every gift')
    && str_contains((string) $linePs[1]['details'], 'The name was first kept under the narrower rule')
    && str_contains((string) $linePs[1]['details'], 'The rule recorded with the name is not changed')
    && preg_match('/Pat|Stored|Declared Road/', (string) $linePs[1]['details']) !== 1 && GdprEraser::verifyAuditChain(REQ_PS) === true,
    json_encode([$secondPs instanceof Throwable ? $secondPs->getMessage() : $secondPs, 'his late gift' => $donorOf($c3[P_PS]['lateUncovered']),
        'the control\'s' => $donorOf($c3[P_QC]['lateUncovered']), 'kept row' => $keptPs2, 'line' => $linePs[1]['details'] ?? null]));
ge_ok('...AND THE ENVELOPES ARE SORTED BY THE SAME WIDER RULE: his envelope in a count that is not yet closed, dated after his declaration ended, keeps its giver and its amount, and the record counts from its service date',
    (int) (ge_row($envelopePs)['giverID'] ?? 0) === P_PS && ge_row($envelopePs)['amount'] === '31.00' && $keptPs2['lastGiftDate'] === $ago(4),
    json_encode([ge_row($envelopePs), $keptPs2['lastGiftDate']]));

// (b) THE CHECKER'S RACE. The clearing used to decide, delete the kept
//     files, and only then open its transaction. A gift recorded in that gap
//     lost its donor. Held open here without changing any code: a second
//     connection holds the kept row, which is the first thing the clearing
//     asks for. While it waits, that connection records a gift of TODAY.
//     Wendy's record is made due first: no hold, and her gift eleven years old.
ge_setting(SITE_F5, GivingRetention::KEY_HOLD, 'false');
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$ago(4000), ge_id($wd['gift'])]);
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$ago(4000), (int) $keptWd1['keptDonorID']]);
$dueFirst = GivingRetention::stateOfKeptRow($mysqli, GivingRetention::ruleForSite(SITE_F5), SITE_F5, P_WD, $ago(4000))['state'];
$connect  = static fn (): mysqli => new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);
$other = $connect();
$other->begin_transaction();
$other->query('SELECT keptDonorID FROM tblGivingKeptDonors WHERE keptDonorID = ' . (int) $keptWd1['keptDonorID'] . ' FOR UPDATE');
// "The retention job": the REAL clearing routine, in a process of its own,
// on a connection of its own.
$jobCode = 'declare(strict_types=1); define("PORTAL_ROOT", getenv("SELFTEST_RACE_ROOT")); $core = getenv("SELFTEST_RACE_CORE");'
    . ' foreach (["App", "GivingRetention", "GdprEraser", "Giving", "Site", "Logger"] as $class) { require_once $core . $class . ".php"; }'
    . ' mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);'
    // ⚠️ `(string)` ON EVERY ONE, AND THE PASSWORD IS WHY. An EMPTY value in the
    //    env array handed to `proc_open()` does not reach the child as an empty
    //    string — the variable is simply absent, so `getenv()` answers FALSE.
    //    PHP then refuses `false` for `new mysqli()`'s `?string $password` and
    //    the child dies with a TypeError before it connects, which this test
    //    reports as the retention job having answered nothing.
    //
    //    An empty password is the ORDINARY local setup (this file's own header
    //    starts a container with `MYSQL_ALLOW_EMPTY_PASSWORD=1`), and CI sets a
    //    password, so the fault appeared only off CI — where nobody had run it
    //    since the tests this file shares a schema with began changing.
    . ' $mysqli = new mysqli((string) getenv("SELFTEST_RACE_HOST"), (string) getenv("SELFTEST_RACE_USER"),'
    . ' (string) getenv("SELFTEST_RACE_PASS"), (string) getenv("SELFTEST_RACE_NAME"), (int) getenv("SELFTEST_RACE_PORT"));'
    . ' $mysqli->set_charset("utf8mb4");'
    . ' echo "JOB ANSWER: " . Portal\\Core\\GdprEraser::clearKeptGivingIdentity((int) $argv[1]) . "\n";';
$job = proc_open([PHP_BINARY, '-r', $jobCode, (string) $keptWd1['keptDonorID']], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $jobPipes, null, getenv() + [
    'SELFTEST_RACE_ROOT' => PORTAL_ROOT, 'SELFTEST_RACE_CORE' => $coreDir,
    'SELFTEST_RACE_HOST' => getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    'SELFTEST_RACE_USER' => getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    'SELFTEST_RACE_PASS' => getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    'SELFTEST_RACE_NAME' => $dbName,
    'SELFTEST_RACE_PORT' => getenv('SELFTEST_DB_PORT') !== false ? (string) getenv('SELFTEST_DB_PORT') : '3306',
]);
// Wait until the database itself says a connection is waiting for a lock in
// THIS database (not for a fixed time: that would make this test a matter
// of luck). Twenty seconds at most.
$jobWaited = false;
for ($tries = 0; $tries < 200 && $jobWaited === false; $tries++) {
    usleep(100000);
    $jobWaited = (int) ge_one(
        'SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l '
        . 'ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID WHERE l.OBJECT_SCHEMA = DATABASE() AND l.OBJECT_NAME = ?',
        's',
        ['tblGivingKeptDonors']
    )['n'] > 0;
    if (proc_get_status($job)['running'] === false) {
        break;
    }
}
$other->query('INSERT INTO tblGivingEntry (siteID, donorID, categoryID, amountPence, `currency`, donatedAt, method) VALUES ('
    . SITE_F5 . ', ' . P_WD . ', ' . (int) $catF[SITE_F5] . ", 9900, 'EUR', '" . $todayG1 . "', 'bank-transfer')");
$raceGift = (int) $other->insert_id;
$other->commit();
$other->close();
$jobSaid = trim((string) stream_get_contents($jobPipes[1]) . (string) stream_get_contents($jobPipes[2]));
$jobExit = proc_close($job);
$keptWdRace  = $keptAt(SITE_F5, P_WD);
$raceDonor   = ge_one('SELECT donorID FROM tblGivingEntry WHERE entryID = ?', 'i', [$raceGift])['donorID'];
ge_ok('THE CHECKER\'S RACE, THE CLEARING DECIDES AGAIN UNDER ITS LOCK: her record was due; the job was made to wait for the kept row, and a gift of TODAY was recorded for her while it waited; the job then answers "not-due", her name is still kept, the gift of today and her old gift still carry her, no line was added to her trail, and THE KEPT STATEMENT FILE IS STILL ON DISK (files are deleted only after the decision)',
    $dueFirst === 'due' && $jobWaited === true && $jobExit === 0 && $jobSaid === 'JOB ANSWER: not-due'
    && $keptWdRace['fullName'] === 'Wendy Done' && $keptWdRace['clearedAt'] === null && $raceDonor !== null && (int) $raceDonor === P_WD
    && $donorOf($wd['gift']) === P_WD && is_file($fileWd) === true && file_get_contents($fileWd) === 'made-up statement for the race',
    json_encode(['due first' => $dueFirst, 'job waited' => $jobWaited, 'job said' => $jobSaid, 'exit' => $jobExit, 'kept name' => $keptWdRace['fullName'], 'gift donor' => $raceDonor, 'file' => is_file($fileWd)]));
// ...and with nothing in its way the same routine does clear a due record,
// file included, so the lock has not simply stopped it working.
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$ago(3990), $raceGift]);
$clearedWd = GdprEraser::clearKeptGivingIdentity((int) $keptWd1['keptDonorID']);
ge_ok('...and with nothing in its way the same routine clears her record once every gift is old: name, both gifts and the kept file together, with its line',
    $clearedWd === 'cleared' && $keptAt(SITE_F5, P_WD)['fullName'] === null && $keptAt(SITE_F5, P_WD)['clearedAt'] !== null
    && $donorOf($wd['gift']) === null && ge_one('SELECT donorID FROM tblGivingEntry WHERE entryID = ?', 'i', [$raceGift])['donorID'] === null
    && is_file($fileWd) === false && GdprEraser::verifyAuditChain(REQ_WD) === true
    && $keptAt(SITE_F5, P_WW)['fullName'] === 'Will Wide',
    json_encode([$clearedWd, $keptAt(SITE_F5, P_WD)]));

// (c) THE CANCEL QUESTION, WIDENED. Xena has no giving records at all. Her
//     run stops at the account's own audit line: the account is not emptied,
//     but the walk has already deleted things of hers.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_XN, 'Xena Nogifts', 'xena.nogifts@selftest.invalid');
$xn = ['membership' => ge_insert('tblUserSites', ['userID' => P_XN], ['siteID' => SITE_F5, 'isActive' => 1])];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_XN, P_XN, 'xena.nogifts@selftest.invalid', 'Xena Nogifts', 'processing');
$askedBefore = [GdprEraser::runHasChangedAnything(REQ_XN), GdprEraser::givingStepHasRun(REQ_XN)];
$stopAtLine(REQ_XN, 'tblUsers');
$firstXn = ge_execute(REQ_XN, P_XN);
ge_dropTrigger('selftest_gdpr_stop_line');
$changedXn = ge_q("SELECT tableName FROM tblErasureAudit WHERE requestID = ? AND action IN ('delete', 'anonymise', 'partial')", 'i', [REQ_XN]);
ge_ok('A RUN THAT HELD NO GIVING RECORDS BUT DELETED SOMETHING: before any run the cancel question answers "nothing changed"; after a run that stopped with her account still hers and her organisation membership already deleted, it answers "something changed" (so the page refuses the cancel), though the narrower giving question still answers "no"',
    $askedBefore === [false, false] && $firstXn instanceof Throwable && $statusF(REQ_XN) === 'pending_review'
    && $accountF(P_XN) === ['fullName' => 'Xena Nogifts', 'emailAddress' => 'xena.nogifts@selftest.invalid', 'isActive' => 1]
    && ge_row($xn['membership']) === null && count($changedXn) >= 1
    && GdprEraser::runHasChangedAnything(REQ_XN) === true && GdprEraser::givingStepHasRun(REQ_XN) === false,
    json_encode([$askedBefore, $statusF(REQ_XN), ge_row($xn['membership']), count($changedXn), GdprEraser::runHasChangedAnything(REQ_XN)]));

// =============================================================================
ge_section('16', 'An organisation far ahead of UTC: a name is cleared by the last place on Earth\'s date, and "Confirmed on" is its own (#604, second check, 13 October 2026)');
// =============================================================================
// Kiritimati is fourteen hours ahead of UTC and the last place on Earth is
// twelve behind, so Kiritimati's own date is one or two days AHEAD of the
// date the clearing goes by, at every hour of every day. That makes this the
// one part of the giving sections that does not depend on when it is run.
//
// Kiri's record is kept until TODAY at the last place on Earth: not yet due.
// On Kiritimati's own calendar that date has already passed. A clearing that
// asked "today" where the organisation is would call the record due and
// empty the name a day or two early, and that cannot be undone. The second
// check planted exactly that at the place that decides
// (GivingRetention::stateOfKeptRow()) and every test passed.
// WHAT THIS CANNOT DO: on 29 February the keep-until date found below can be
// the day AFTER today (no date two years earlier lands on a 29th), and for
// most of that one day Kiritimati's own date is that same day after. The
// check still passes on correct code then, but could not see the fault.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_K, 'timezone' => 'Pacific/Kiritimati']);
$catK = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_K]));
ge_user(P_Q, 'Kiri Ahead', 'kiri.ahead@selftest.invalid');
$q = ['declaration' => ge_declaration(SITE_K, P_Q, $ago(900), '9 Dateline Drive', 'DL9 9DL'), 'gift' => ge_gift(SITE_K, P_Q, $ago(5), 300, $catK)];
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_Q, P_Q, 'kiri.ahead@selftest.invalid', 'Kiri Ahead', 'processing');
$resultQ = ge_execute(REQ_Q, P_Q);
$keptQ   = (int) (ge_one('SELECT keptDonorID FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?', 'ii', [SITE_K, P_Q])['keptDonorID'] ?? 0);
// The same line as section 12: one year kept, no year end, so "keep until" is
// the last gift plus two calendar years. `notDue` is the earliest last-gift
// date whose record is kept until today (the last place's) or later.
ge_q('UPDATE tblGivingKeptDonors SET lastGiftDate = ? WHERE keptDonorID = ?', 'si', [$edge['notDue'], $keptQ]);
ge_q('UPDATE tblGivingEntry SET donatedAt = ? WHERE entryID = ?', 'si', [$edge['notDue'], ge_id($q['gift'])]);
$ownDateK = static fn (): string => ge_now()->setTimezone(new DateTimeZone('Pacific/Kiritimati'))->format('Y-m-d'); // worked out here, not by the code under test
$ownK     = $ownDateK();
// The administrator there ticks "confirmed", through the real save. Its rule
// 3 ("a slip of the finger must not clear records") is decided on the date
// the clearing goes by: on that date nothing becomes due, so the save goes
// through without the "I understand" box. Decided on Kiritimati's own date
// it would be refused, as about to clear one record.
$tickK = GivingRetention::saveForSite($mysqli, SITE_K, $form(['years' => '1', 'confirmed' => '1']));
$ruleK = GivingRetention::ruleForSite(SITE_K);
ge_ok('"CONFIRMED ON" IS THE ORGANISATION\'S OWN DATE, for one fourteen hours ahead of UTC: the tick is saved with Kiritimati\'s date, which is later than the date the clearing goes by; and the save is not refused as "about to clear a record", because that is decided on the last place on Earth\'s date',
    is_array($resultQ) === true && $resultQ['failed'] === 0 && $keptQ > 0 && $tickK['saved'] === true && $tickK['newlyDue'] === 0 && $ruleK['confirmed'] === true && $ruleK['years'] === 1
    && in_array($ruleK['confirmedOn'], [$ownK, $ownDateK()], true) === true && $ruleK['confirmedOn'] > $todayG1 && $ruleK['timezone'] === ''
    && \Portal\Core\Site::timezone(SITE_K) === 'Pacific/Kiritimati',
    json_encode([$tickK, 'confirmedOn' => $ruleK['confirmedOn'], 'Kiritimati\'s own date' => $ownK, 'the last place\'s' => $todayG1, 'the rule\'s zone' => $ruleK['timezone'],
        'the pages\' zone for it' => \Portal\Core\Site::timezone(SITE_K)]));
$stateK   = GivingRetention::stateOfKeptRow($mysqli, $ruleK, SITE_K, P_Q, $edge['notDue']);
$askedK   = GdprEraser::clearKeptGivingIdentity($keptQ);
$keptKNow = ge_one('SELECT fullName, address, clearedAt FROM tblGivingKeptDonors WHERE keptDonorID = ?', 'i', [$keptQ]);
ge_ok('KEPT UNTIL TODAY AT THE LAST PLACE ON EARTH IS NOT CLEARED, though in Kiritimati that date has already passed: confirmed, no hold, the account emptied, and the clearing still answers "not-due"; the name, the address and the gift\'s donor are all still there. It answers so at every hour of the day',
    $stateK['state'] === 'not-due' && $stateK['today'] === $todayG1 && $stateK['accountEmptied'] === true && $stateK['keepUntil'] >= $todayG1
    && $askedK === 'not-due' && $keptKNow['fullName'] === 'Kiri Ahead' && $keptKNow['address'] === '9 Dateline Drive' && $keptKNow['clearedAt'] === null
    && (int) ge_row($q['gift'])['donorID'] === P_Q && ge_row($q['declaration'])['address'] === '9 Dateline Drive',
    json_encode(['state' => $stateK, 'the clearing said' => $askedK, 'kept row' => $keptKNow, 'Kiritimati\'s own date' => $ownK]));

// =============================================================================
ge_section('17', 'The activity log: an erased person\'s records keep what happened and lose everything that points at them (#626, 27 October 2026)');
// =============================================================================
// WHAT THIS IS FOR. The written list names six columns as what makes this
// table personal, and until #626 the erasure emptied one of them. Everything
// else stayed: the address the request came from, the browser's name, the
// request's headers, the fingerprint of the browser session, and the short
// list of facts about the session — which held the very account number the
// erasure had just emptied in the column beside it. An address and a browser
// name together identify a household.
//
// The coverage test (tools/gdpr-coverage-selftest.php) proves the INSTRUCTION
// is there and cannot be hidden. This proves the statement it builds actually
// runs on a database, and that it touches nothing it should not: a record of
// somebody else's, and a record written when nobody was signed in.
//
// WHAT IS KEPT ON PURPOSE: what happened, when, and which organisation it
// happened under. That is the whole reason for keeping an activity log, and
// those three say nothing about who the person was.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_LOG, 'Ray Record', 'ray.record@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

// Three of the person's own records and two that must not be touched.
$logInsert = static function (?int $user, string $type, string $description, ?string $session, ?string $ip, ?string $agent, ?string $facts, ?string $headers): int {
    ge_q(
        'INSERT INTO tblActivityLogs (siteID, userID, activityType, activityDescription, sessionID, visitorIP, userAgent, sessionDataSnapshot, requestHeaders) '
        . 'VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)',
        'isssssss',
        [$user, $type, $description, $session, $ip, $agent, $facts, $headers]
    );
    // The connection is a global that ge_q() reaches for; a closure does not
    // see it, so the new row's number is asked for in SQL rather than read off
    // the connection object. The first draft read $mysqli->insert_id here, got
    // null, and every check in this section failed with "null" for every row.
    return (int) (ge_one('SELECT LAST_INSERT_ID() AS n')['n'] ?? 0);
};
$fingerprint = 'sha256:' . str_repeat('a', 64);
$facts       = '{"format":"facts-1","signedIn":true,"userID":' . P_LOG . ',"organisationID":1}';
$logFull   = $logInsert(P_LOG, 'LoginLocal', 'Ray signed in', $fingerprint, '203.0.113.9', 'Mozilla/5.0 (Ray\'s laptop)', $facts, '{"Accept-Language":"en-GB","Referer":"/dashboard"}');
$logSparse = $logInsert(P_LOG, 'ExpenseSubmitted', 'Ray sent in a claim', $fingerprint, '203.0.113.9', null, null, null);
$logNoSess = $logInsert(P_LOG, 'PasswordChanged', 'Ray changed their password', null, '198.51.100.4', 'curl/8.4.0', null, null);
// Somebody else's record, with the SAME fingerprint and address — two people
// behind one router, or a shared machine. It must survive untouched: this is
// the shape that caught an earlier erasure wiping other people's names.
$logOther  = $logInsert(D, 'LoginLocal', 'Dee signed in', $fingerprint, '203.0.113.9', 'Mozilla/5.0 (Dee\'s laptop)', '{"format":"facts-1","signedIn":true,"userID":' . D . '}', '{"Accept-Language":"en-GB"}');
// A record written when nobody really was signed in: no session of any kind,
// so nothing on it can be matched to anybody. Genuinely not this person's.
$logAnon   = $logInsert(null, 'LoginFailed', 'a wrong password', null, '203.0.113.9', 'Mozilla/5.0 (Ray\'s laptop)', null, '{"Accept-Language":"en-GB"}');
// ───── A RECORD IN THE OLD SHAPE (#626) ─────
// A record of the person's OWN, written while they were signed in, whose
// `userID` COLUMN is empty because the call passed no number — and whose
// session facts name them all the same. That was the ordinary shape of a
// sign-in record until 27 October 2026, when Logger::activity() began filling
// the column; records written before it still look like this, and the cleaner
// is what deals with them.
$logFactsOnly = $logInsert(null, 'LoginLocal', 'Ray signed in, by a call that passed no account number', $fingerprint, '203.0.113.9', 'Mozilla/5.0 (Ray\'s laptop)', $facts, '{"Accept-Language":"en-GB","Referer":"/dashboard"}');

$readLog = static fn (int $id): ?array => ge_one(
    'SELECT userID, activityType, activityDescription, sessionID, visitorIP, userAgent, sessionDataSnapshot, requestHeaders, siteID, timestamp '
    . 'FROM tblActivityLogs WHERE logID = ?',
    'i',
    [$id]
);
$otherBefore     = $readLog($logOther);
$anonBefore      = $readLog($logAnon);
$factsOnlyBefore = $readLog($logFactsOnly);

ge_request(REQ_LOG, P_LOG, 'ray.record@selftest.invalid', 'Ray Record', 'processing');
$resultLog = ge_execute(REQ_LOG, P_LOG);

$full   = $readLog($logFull);
$sparse = $readLog($logSparse);
$noSess = $readLog($logNoSess);

// Everything that points at the person is empty. Written out column by column
// rather than as a loop, so a failure says which one was left behind.
$emptied = static fn (?array $row): bool => is_array($row) === true
    && $row['userID'] === null
    && $row['sessionID'] === null
    && $row['visitorIP'] === null
    && $row['userAgent'] === null
    && $row['sessionDataSnapshot'] === null
    && $row['requestHeaders'] === null;

ge_ok('THE ERASED PERSON\'S ACTIVITY RECORDS LOSE EVERY DETAIL THAT POINTS AT THEM: the account number, the address the request came from, the browser\'s name, the request\'s headers, the session\'s fingerprint and the facts about the session are all empty, on a record that held all six and on two that held only some',
    is_array($resultLog) === true && $resultLog['failed'] === 0
    && $emptied($full) === true && $emptied($sparse) === true && $emptied($noSess) === true,
    json_encode(['the run' => is_array($resultLog) === true ? ['failed' => $resultLog['failed'], 'steps' => $resultLog['steps'] ?? null] : (string) $resultLog,
        'held all six' => $full, 'held some' => $sparse, 'no session' => $noSess]));

ge_ok('AND THE RECORD OF WHAT HAPPENED IS KEPT: the kind of activity, its description, the moment and the organisation are all exactly as they were, so the log still serves running and repairing the portal',
    is_array($full) === true
    && $full['activityType'] === 'LoginLocal' && $full['activityDescription'] === 'Ray signed in'
    && (int) $full['siteID'] === 1
    && is_array($sparse) === true && $sparse['activityType'] === 'ExpenseSubmitted'
    && is_array($noSess) === true && $noSess['activityType'] === 'PasswordChanged',
    json_encode(['held all six' => $full, 'held some' => $sparse, 'no session' => $noSess]));

ge_ok('SOMEBODY ELSE\'S RECORD IS NOT TOUCHED, although it carries the SAME session fingerprint and the SAME address as the erased person\'s: every column of it is as it was',
    ge_same($otherBefore, $readLog($logOther)) === true,
    json_encode(['before' => $otherBefore, 'after' => $readLog($logOther)]));

ge_ok('A RECORD WRITTEN WITH NO SESSION AT ALL IS NOT TOUCHED EITHER: it has no account number and no session, so nothing on it can be matched to anybody',
    ge_same($anonBefore, $readLog($logAnon)) === true,
    json_encode(['before' => $anonBefore, 'after' => $readLog($logAnon)]));

// ─────────────────────────────────────────────────────────────────────────────
// A RECORD WRITTEN BEFORE #626: THE ERASURE ALONE DOES NOT REACH IT, AND THAT
// IS EXPECTED — SOMETHING ELSE FINISHES THE JOB.
//
// An erasure finds a person's records by ONE column, `userID`. Until 27
// October 2026 Logger::activity() wrote NULL into that column whenever the
// caller named nobody (roughly half its callers, the ordinary password sign-in
// among them), while the facts beside it named the person. So an erasure went
// straight past those records and left the person's address, browser name,
// headers and account number on them.
//
// THAT IS FIXED, BUT NOT HERE AND NOT BY THE ERASURE. Two things fixed it, and
// an earlier draft of this section got the answer wrong in a way worth
// recording: it treated "empty userID column" as "nobody was signed in" and
// PASSED, so the test agreed that leaving the person's details on their own
// records was right. In this portal those are different things.
//   1. Logger::activity() now fills the column from the session, so every
//      record written from now on names its person and this instruction
//      reaches it. Proved in tools/activity-log-selftest.php.
//   2. Portal\Core\ActivityLogCleaner brings older records into line as it
//      walks the log in pieces — or, where the person has already been erased,
//      clears what the record still says about them, which finishes an erasure
//      that could not reach it. Migration 221 sends it back through the log.
//      Also proved there, including that it must never RE-LINK an erased
//      person, which would undo their erasure.
//
// WHAT THIS CHECK IS FOR, THEN. It holds the boundary: the erasure by itself
// changes only what names the person, and an older record that names nobody is
// left for the cleaner rather than guessed at. **If this check ever fails, it
// means the erasure has started reaching records that do not name the person —
// which can only be by guessing from a fingerprint or a session copy. Do not
// make it pass by loosening it: a shared machine means one fingerprint is not
// proof of one person, and that is how this eraser has wiped other people's
// records before.**
// ─────────────────────────────────────────────────────────────────────────────
$factsOnlyAfter = $readLog($logFactsOnly);
ge_ok('A RECORD WRITTEN BEFORE #626, naming nobody in its own column, is left exactly as it is by the erasure itself — not guessed at from its fingerprint or its session copy. Those records are brought into line, or cleared, by ActivityLogCleaner (migration 221); the erasure changes only what names the person',
    ge_same($factsOnlyBefore, $factsOnlyAfter) === true
    && is_array($factsOnlyAfter) === true
    && $factsOnlyAfter['userID'] === null
    && is_string($factsOnlyAfter['sessionDataSnapshot']) === true
    && str_contains((string) $factsOnlyAfter['sessionDataSnapshot'], '"userID":' . P_LOG) === true
    && $factsOnlyAfter['visitorIP'] === '203.0.113.9',
    json_encode(['before' => $factsOnlyBefore, 'after' => $factsOnlyAfter,
        'what this means' => 'if this check FAILED, the erasure has begun reaching records that do not name the person — read the comment above it before changing anything']));

// =============================================================================
ge_section('18', 'Rows a restore kept: an erased person\'s sign-in codes go from the holding table too (#694, 31 October 2026)');
// =============================================================================
// WHAT THIS IS FOR, AND WHY IT IS NOT OPTIONAL. Since #694 a restore that
// cannot put a table back KEEPS the rows the database's own rules removed, in
// `tblRestoreHeldRows`, so an administrator can put them back or discard them
// deliberately instead of losing them in silence.
//
// Two kinds of row are kept, and one of them is authentication material: the
// two-factor backup codes of `tblTotpBackupCodes`, spent ones included. That makes the
// holding table a SECOND COPY of something the erasure already deletes — and a
// second copy outside the erasure's reach would mean a person asked to be
// erased, was told they had been, and the hash of their sign-in codes sat in
// another table until somebody happened to press Discard.
//
// BE EXACT ABOUT WHAT A KEPT CODE ROW HOLDS. An earlier version of this comment
// said it carried their e-mail address as well. It does not:
// `tblTotpBackupCodes` is (codeID, userID, codeHash, isUsed, usedAt, createdAt)
// and has no e-mail column — so a check looking for an address here could never
// fail, and one of them did not. The independent check caught it. What a kept
// row really gives away about a person is the `userID` column beside it, which
// is what the instruction matches on, and the code hash itself.
//
// The owner chose to keep both kinds on 31 October 2026, having been told that
// about the codes. So the erasure half was not a nicety; it was the condition.
//
// The coverage test (tools/gdpr-coverage-selftest.php) proves the INSTRUCTION
// is in the written list and cannot be hidden. This proves the statement it
// builds really runs, really deletes, and touches nobody else's row.
//
// WHY `delete` AND NOT `anonymise`. A kept row has no value of its own: it is a
// copy of a row that either goes back whole or does not go back. Blanking the
// person out of it would leave a row that cannot be put back and cannot be
// read, which is worse than no row at all.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_HELD, 'Hugh Held', 'hugh.held@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

$heldInsert = static function (string $table, ?int $site, ?int $user, string $json): int {
    ge_q(
        'INSERT INTO tblRestoreHeldRows (tableName, siteID, userID, rowJson, snapshotName, heldAtUtc) '
        . 'VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())',
        'siiss',
        [$table, $site, $user, $json, 'upgrade-20260901-120000']
    );
    return (int) (ge_one('SELECT LAST_INSERT_ID() AS n')['n'] ?? 0);
};
// The person's own: one still waiting, one already put back. BOTH must go, and
// BE EXACT ABOUT WHY, because an earlier version of this comment was wrong
// twice: it said a marked row "still holds their e-mail address and their
// codes". There is no e-mail column (said correctly 25 lines above), and since
// #694's fix round a marked row has `rowJson` EMPTIED, so it holds no codes
// either. What it still does is NAME THE PERSON, in the `userID` column the
// instruction matches on, beside which snapshot it came from and when. That is
// what has to go. The marked fixture therefore has `rowJson` null, exactly as
// the portal now writes one — a fixture in a state production cannot produce
// would be testing something that cannot happen.
$heldWaiting = $heldInsert('tblTotpBackupCodes', null, P_HELD, '{"codeID":970960,"userID":' . P_HELD . ',"codeHash":"not-a-real-hash-1","isUsed":0}');
$heldDone    = $heldInsert('tblTotpBackupCodes', null, P_HELD, '{"codeID":970961,"userID":' . P_HELD . ',"codeHash":"not-a-real-hash-2","isUsed":0}');
ge_q('UPDATE tblRestoreHeldRows SET putBackAtUtc = UTC_TIMESTAMP(), rowJson = NULL WHERE heldID = ?', 'i', [$heldDone]);
// Somebody else's, and one belonging to no person at all (a settings row).
// Neither may be touched: an erasure that cleared the whole table would
// destroy another person's only copy of their own codes.
$heldOther   = $heldInsert('tblTotpBackupCodes', null, D, '{"codeID":970962,"userID":' . D . ',"codeHash":"not-a-real-hash-3","isUsed":0}');
$heldNobody  = $heldInsert('tblSettings', 1, null, '{"settingID":970963,"siteID":1,"settingKey":"org.address.line1","settingValue":"an address"}');

$readHeld = static fn (int $id): ?array => ge_one(
    'SELECT heldID, tableName, siteID, userID, rowJson, snapshotName, putBackAtUtc FROM tblRestoreHeldRows WHERE heldID = ?',
    'i',
    [$id]
);
$otherHeldBefore  = $readHeld($heldOther);
$nobodyHeldBefore = $readHeld($heldNobody);

ge_ok('four kept rows are on file before the erasure: two of the person\'s (one waiting, one already put back), one of somebody else\'s and one belonging to no person',
    $readHeld($heldWaiting) !== null && $readHeld($heldDone) !== null
    && $otherHeldBefore !== null && $nobodyHeldBefore !== null,
    json_encode(['waiting' => $readHeld($heldWaiting), 'put back' => $readHeld($heldDone),
        'someone else' => $otherHeldBefore, 'nobody' => $nobodyHeldBefore]));

ge_request(REQ_HELD, P_HELD, 'hugh.held@selftest.invalid', 'Hugh Held', 'processing');
$resultHeld = ge_execute(REQ_HELD, P_HELD);

ge_ok('THE ERASED PERSON\'S KEPT ROWS ARE GONE FROM THE HOLDING TABLE — the one still waiting AND the one already put back, because a marked row still NAMES THE PERSON in the column the instruction matches on, even with its copy of the data emptied',
    is_array($resultHeld) === true && $resultHeld['failed'] === 0
    && $readHeld($heldWaiting) === null && $readHeld($heldDone) === null,
    json_encode(['the run' => is_array($resultHeld) === true ? ['failed' => $resultHeld['failed']] : (string) $resultHeld,
        'waiting' => $readHeld($heldWaiting), 'put back' => $readHeld($heldDone)]));

ge_ok('SOMEBODY ELSE\'S KEPT ROW IS NOT TOUCHED: every column of it is as it was, so one person\'s erasure cannot destroy another\'s only copy of their own sign-in codes',
    ge_same($otherHeldBefore, $readHeld($heldOther)) === true,
    json_encode(['before' => $otherHeldBefore, 'after' => $readHeld($heldOther)]));

ge_ok('AND A KEPT ROW THAT BELONGS TO NO PERSON IS NOT TOUCHED EITHER: a per-organisation settings row names nobody, so there is nothing on it to erase',
    ge_same($nobodyHeldBefore, $readHeld($heldNobody)) === true,
    json_encode(['before' => $nobodyHeldBefore, 'after' => $readHeld($heldNobody)]));

// Asked of the WHOLE table, not of the two rows this section made, so a third
// row written by something else would be caught — and asked two ways, because
// the instruction matches on `userID` and a WAITING row also names the person
// inside its JSON. (A marked row's JSON is NULL and matches nothing either way,
// which is why the first clause is the one that proves a marked row went.)
//
// 🔍 THE SECOND CLAUSE USES JSON_EXTRACT, NOT `LIKE`, AND THAT IS THE THIRD
//    TIME THIS SHAPE HAS BEEN CAUGHT HERE. It was written
//    `rowJson LIKE '%"userID":920202%'`, which counts 0 for EVERY database
//    state, so it passed on an eraser that deleted nothing — in the very fix
//    for two earlier clauses that could never fail.
//
//    Why: `rowJson` is a real `JSON` column, and MySQL NORMALISES JSON on
//    storage. Measured on mysql:8.0.36, the row above comes back as
//      {"codeID": 970960, "isUsed": 0, "userID": 920202, "codeHash": "..."}
//    — keys reordered AND a space after every colon. So the un-spaced pattern
//    matches nothing, and the spaced one matches.
//
//    DO NOT "FIX" IT BY ADDING THE SPACE. On MariaDB `JSON` is an alias for
//    `LONGTEXT` and nothing is normalised, so the un-spaced pattern WOULD
//    match there: a `LIKE` either way is vacuous on one engine and live on the
//    other, which is the worst of both. JSON_EXTRACT asks the question itself
//    and works on both.
ge_ok('nothing of the erased person is left anywhere in the holding table, asked of the whole table and both by the column and inside the kept row',
    (int) (ge_one('SELECT COUNT(*) AS n FROM tblRestoreHeldRows WHERE userID = ?', 'i', [P_HELD])['n'] ?? -1) === 0
    && (int) (ge_one('SELECT COUNT(*) AS n FROM tblRestoreHeldRows WHERE JSON_EXTRACT(rowJson, \'$.userID\') = ?', 'i', [P_HELD])['n'] ?? -1) === 0,
    json_encode(ge_q('SELECT heldID, userID, rowJson FROM tblRestoreHeldRows')));

ge_q('DELETE FROM tblRestoreHeldRows WHERE heldID IN (?, ?)', 'ii', [$heldOther, $heldNobody]);

// =============================================================================
ge_section('19', 'A pastoral visit\'s notes, reached through the case: emptied for the subject, untouched for anybody else (#709, 2 November 2026)');
// =============================================================================
// WHY THIS SECTION EXISTS. Every other instruction in the erasure says "this
// table, this column, this person's number". A pastoral visit does not work
// that way: its notes describe the person being CARED FOR, and the only
// account numbers on the row are the WORKER who made the visit and the worker
// its follow-up was given to. The subject is one table up, on
// `tblCareCase.personUserID`. So since #709 one instruction finds its rows
// through a parent table, and this is the section that proves what it does.
//
// 🛑 THE OBVIOUS SHORTCUT IS THE DESTRUCTIVE ONE, which is why the third
//    person below matters more than the first. Hanging the notes off
//    `visitedByID` would empty the safeguarding notes of every visit the
//    erased WORKER ever made - other people's records, about people who never
//    asked for anything - and would still reach not one note about the person
//    who did ask. Both halves are bad, and the second half is why nobody would
//    notice the first.
//
// The world, four cases on purpose:
//   1. The person's OWN case, with two visits: one they made themselves and
//      one a colleague made. BOTH notes must go - the note is about the
//      subject whoever typed it.
//   2. Somebody else's case, with a visit the erased person made. Its note
//      must SURVIVE, and only their own number comes off it.
//   3. A case with NO subject at all (`personUserID` is null). Nothing on it
//      may change: a null must never match a person.
//   4. Section 3b already covers a second visit on somebody else's case,
//      through a different column, and its two clauses are load-bearing for
//      this feature now - see the note there.
//
// WHAT THIS CANNOT SHOW, said plainly, and it was UNDERSTATED until the fix
// round. A correctly ordered run never reaches the run-time guard's refusal at
// all: reaching the ordering half needs the instruction to sit BELOW its
// parent's in the list, which `tools/gdpr-coverage-selftest.php` refuses
// outright, and reaching the earlier-run half needs a trail a correct run does
// not produce. So the guard's LOGIC is asked directly at the end of this
// section, over a hand-made audit trail, and that is the only cover it has.
//
// What is covered, and was not before: the coverage test now pins that
// `processEntry()` still CALLS the guard and still fails the step on its
// answer. Both were planted and both went red. Before that, replacing the
// whole call with `if (false)` left every check in this file and that one
// green.
//
// What is still covered by NOTHING: the live path through `processEntry()`
// with a real refusal - the audit line it writes, and what an administrator
// sees afterwards. Those are read, not run.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_CARE, 'Ces Cared', 'ces.cared@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

// 1. The person's own case.
$ownCase   = ge_linked('tblCareCase', ['personUserID' => P_CARE, 'openedByID' => D], ['siteID' => 1, 'summary' => 'Ces is in hospital']);
// #703: every visit carries its visitor's name, as `care/visit-save.php` writes it.
$ownVisitA = ge_linked('tblCareVisit', ['visitedByID' => P_CARE, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($ownCase), 'notes' => 'Ces says the ward is noisy.', 'visitedByName' => 'Ces Cared']);
$ownVisitB = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => P_CARE],
    ['caseID' => ge_id($ownCase), 'notes' => 'Took Ces some shopping; family are worried.', 'visitedByName' => 'Dee Control']);
// 2. Somebody else's case, visited by the person being erased.
$otherCase  = ge_linked('tblCareCase', ['personUserID' => C, 'openedByID' => D], ['siteID' => 1, 'summary' => 'Cal is bereaved']);
$otherVisit = ge_linked('tblCareVisit', ['visitedByID' => P_CARE, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($otherCase), 'notes' => 'Cal is coping; will ring again next week.', 'visitedByName' => 'Ces Cared']);
// 3b. A case the erased person OPENED, about somebody else. This is the one
//     that catches the destructive mistake, and WITHOUT IT NOTHING DOES -
//     measured, not assumed. Pointing `personCol` at `tblCareCase.openedByID`
//     was planted with the rule's guard disabled, and every other case in this
//     world was opened by the control person, so the step matched NOTHING: the
//     plant went red only on "the person's own notes are emptied", and the
//     third-party check passed because nothing had been emptied at all. A
//     plant that will not go red for the right reason means the FIXTURE is
//     dead, and a passing run cannot tell you which.
$openedCase  = ge_linked('tblCareCase', ['personUserID' => C, 'openedByID' => P_CARE], ['siteID' => 1, 'summary' => 'Cal is in hospital too', 'openedByName' => 'Ces Cared']);
$openedVisit = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($openedCase), 'notes' => 'Cal is comfortable; ward staff are kind.']);
// 3. A case with nobody named on it, and a visit on it.
// ⚠️ `personUserID` goes in `$fixed`, NOT in the people list. ge_insert()
//    reads the people list with `?? $other`, and `null ?? D` is D - so writing
//    it there named this case after the CONTROL person and the fixture proved
//    nothing it claimed to. Caught by its own "the world is as it should be"
//    check, which is what that check is for.
$noOneCase  = ge_linked('tblCareCase', ['openedByID' => D], ['siteID' => 1, 'personUserID' => null, 'summary' => 'A walk-in, name not taken']);
$noOneVisit = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($noOneCase), 'notes' => 'Spoke at the door; nothing needed.']);

$careWas = [
    'ownVisitA'  => ge_row($ownVisitA),
    'ownVisitB'  => ge_row($ownVisitB),
    'otherVisit' => ge_row($otherVisit),
    'noOneVisit' => ge_row($noOneVisit),
    'otherCase'  => ge_row($otherCase),
    'noOneCase'  => ge_row($noOneCase),
    'openedCase' => ge_row($openedCase),
    'openedVisit' => ge_row($openedVisit),
];

ge_ok('the made-up world is as it should be before the erasure: three notes on three different cases, and the person\'s own case really names them',
    $careWas['ownVisitA']['notes'] === 'Ces says the ward is noisy.'
    && $careWas['ownVisitB']['notes'] === 'Took Ces some shopping; family are worried.'
    && $careWas['otherVisit']['notes'] === 'Cal is coping; will ring again next week.'
    && $careWas['noOneVisit']['notes'] === 'Spoke at the door; nothing needed.'
    && (int) ge_row($ownCase)['personUserID'] === P_CARE
    && (int) $careWas['otherCase']['personUserID'] === C
    && $careWas['noOneCase']['personUserID'] === null
    // The fourth case: OPENED by the person being erased, ABOUT Cal. Both
    // halves are checked, because if either were wrong the plant that matters
    // would pass on a dead fixture again.
    && (int) $careWas['openedCase']['openedByID'] === P_CARE
    && (int) $careWas['openedCase']['personUserID'] === C
    && $careWas['openedVisit']['notes'] === 'Cal is comfortable; ward staff are kind.',
    json_encode($careWas));

ge_request(REQ_CARE, P_CARE, 'ces.cared@selftest.invalid', 'Ces Cared', 'processing');
$resultCare = ge_execute(REQ_CARE, P_CARE);
$careNow    = [
    'ownVisitA'  => ge_row($ownVisitA),
    'ownVisitB'  => ge_row($ownVisitB),
    'otherVisit' => ge_row($otherVisit),
    'noOneVisit' => ge_row($noOneVisit),
    'otherCase'  => ge_row($otherCase),
    'noOneCase'  => ge_row($noOneCase),
    'openedCase' => ge_row($openedCase),
    'openedVisit' => ge_row($openedVisit),
];

ge_ok('the run finished with no failed step',
    is_array($resultCare) === true && $resultCare['failed'] === 0,
    $resultCare instanceof Throwable ? get_class($resultCare) . ': ' . $resultCare->getMessage() : json_encode($resultCare));

// 📌 The note the person typed about THEMSELVES, and the note a colleague
//    typed about them. Both go, and both are needed: if only the first went,
//    the instruction would be matching on the worker after all.
ge_ok('BOTH notes on the person\'s OWN case are emptied - the one they typed themselves AND the one a colleague typed about them',
    $careNow['ownVisitA']['notes'] === null && $careNow['ownVisitB']['notes'] === null,
    json_encode([$careWas['ownVisitA']['notes'], $careNow['ownVisitA']['notes'],
        $careWas['ownVisitB']['notes'], $careNow['ownVisitB']['notes']]));

// 📌 And NOTHING ELSE about those visits changed. The date, the kind of visit,
//    the follow-up date and - the one that matters - `caseID` are all as they
//    were: a visit detached from its case is not an anonymised record, it is
//    rubble with every word of the note still in it. The colleague's number
//    stays on the visit they made; only the erased person's own comes off.
// CHANGED by #703 (D-016): the erased person's number as the VISITOR is kept
// now, with their name, even on a visit to their own case. That shape - a
// person who is both the visitor and the subject of a case - is SETTLED by the
// owner's decision D-112 (10 November 2026): keep it, uniformly, with no
// special case, declining the option to remove the visitor's name when they
// are the case's subject. This check is the pin D-112 names: if somebody adds
// that special case, `visitedByID` here goes empty and this goes red.
ge_ok('...and only the note changes: the visit keeps its date, its kind, its follow-up, its CASE and who made it (#703), and the colleague keeps their name on their own visit',
    ge_same($careWas['ownVisitA'], $careNow['ownVisitA'], ['notes']) === true
    && (int) $careNow['ownVisitA']['visitedByID'] === P_CARE
    && (int) $careNow['ownVisitA']['caseID'] === ge_id($ownCase)
    && (int) $careNow['ownVisitA']['followUpAssignedToID'] === D
    && ge_same($careWas['ownVisitB'], $careNow['ownVisitB'], ['notes', 'followUpAssignedToID']) === true
    && (int) $careNow['ownVisitB']['visitedByID'] === D
    && $careNow['ownVisitB']['followUpAssignedToID'] === null
    && (int) $careNow['ownVisitB']['caseID'] === ge_id($ownCase),
    json_encode([$careNow['ownVisitA'], $careNow['ownVisitB']]));

// 📌 THE ONE THAT WOULD CATCH THE DESTRUCTIVE MISTAKE. This visit was made BY
//    the erased person, on CAL's case. Cal never asked for anything. If the
//    instruction matched on `visitedByID`, or if the parent column were
//    pointed at `openedByID`, this note would be gone.
// CHANGED by #703 (D-016): it used to lose the erased person's number. It
// is now kept whole - the note is Cal's record, and who made the visit is
// kept by the owner's decision.
ge_ok('A VISIT THE ERASED PERSON MADE ON SOMEBODY ELSE\'S CASE KEEPS ITS NOTE, and keeps them as the person who made it (#703, D-016), because the note is Cal\'s record and not theirs to erase',
    $careNow['otherVisit']['notes'] === 'Cal is coping; will ring again next week.'
    && ge_same($careWas['otherVisit'], $careNow['otherVisit']) === true
    && (int) $careNow['otherVisit']['visitedByID'] === P_CARE
    && $careNow['otherVisit']['visitedByName'] === 'Ces Cared'
    && ge_same($careWas['otherCase'], $careNow['otherCase']) === true
    && (int) $careNow['otherCase']['personUserID'] === C,
    json_encode([$careNow['otherVisit'], $careNow['otherCase']]));

// 📌 THE OTHER HALF OF THE DESTRUCTIVE MISTAKE, one table up. This case was
//    OPENED by the person being erased and is ABOUT Cal. If `personCol` named
//    who opened the case rather than who it is about, this note - somebody
//    else's safeguarding record - would be gone, and the erased person's own
//    notes would still be there. Only this fixture can make that plant fail
//    for the right reason.
ge_ok('A CASE THE ERASED PERSON OPENED, ABOUT SOMEBODY ELSE, KEEPS ITS VISIT NOTE: the case is Cal\'s record, and who opened it is not who it is about',
    $careNow['openedVisit']['notes'] === 'Cal is comfortable; ward staff are kind.'
    && ge_same($careWas['openedVisit'], $careNow['openedVisit']) === true
    // CHANGED by #703 round 2 (D-110): who opened the case is KEPT now, so
    //    the case comes through whole; it used to require openedByID emptied.
    && ge_same($careWas['openedCase'], $careNow['openedCase']) === true
    && (int) $careNow['openedCase']['openedByID'] === P_CARE
    && (int) $careNow['openedCase']['personUserID'] === C,
    json_encode([$careNow['openedVisit'], $careNow['openedCase']]));

// 📌 A null must never match a person. In SQL it does not, but the whole point
//    of this form is a subquery, and `IN (SELECT ... WHERE col = ?)` would
//    behave very differently if somebody "helpfully" added a COALESCE.
ge_ok('a case with NOBODY named on it is not touched, nor is its visit: a missing subject never matches the person being erased',
    ge_same($careWas['noOneCase'], $careNow['noOneCase']) === true
    && ge_same($careWas['noOneVisit'], $careNow['noOneVisit']) === true
    && $careNow['noOneVisit']['notes'] === 'Spoke at the door; nothing needed.',
    json_encode([$careNow['noOneCase'], $careNow['noOneVisit']]));

// 📌 The audit trail. Two rows reported, not four: the two visits on the
//    person's own case. A count of 3 or 4 would mean the step had reached
//    somebody else's record, which is the whole thing this guards.
$careLines = array_values(array_filter(ge_audit(REQ_CARE), static fn (array $l): bool => $l['tableName'] === 'tblCareVisit'));
// CHANGED by #703 (D-016): the second line is a KEEP now, for the two visits
// the erased person made, and a keep line names no row count.
ge_ok('the trail says the step reached exactly TWO rows and HOW it found them, then that who made a visit is KEPT (#703), then the line that detaches the follow-up worker',
    count($careLines) === 3
    && $careLines[0]['recordKey'] === '2 rows'
    && str_starts_with((string) $careLines[0]['details'], 'matched through `tblCareCase`.`personUserID`.')
    && $careLines[1]['action'] === 'retain'
    && str_starts_with((string) $careLines[1]['details'], 'kept on purpose: pastoral visits you made keep your name')
    && $careLines[2]['recordKey'] === '1 rows'
    && str_contains((string) $careLines[2]['details'], 'who its follow-up was given to is detached'),
    json_encode($careLines));

// 📌 THE RUN-TIME GUARD, asked directly. Its logic has been wrong TWICE, in
//    opposite directions, and both are pinned below.
//
//    Version 1 read the WHOLE request's audit trail. A request whose first run
//    had a failed step is put back to `pending_review` and run again, so the
//    second run always saw the first run's `tblCareCase` line and refused this
//    step for ever: the request could never be completed. Section 6 found it.
//
//    Version 2 read only THIS run's lines - and that reopened the very fault
//    the guard exists to stop, one step further on. On a second run the
//    parent's change is not "from this run", so the step was ALLOWED, the link
//    was already gone, the look-up found nothing, and the step wrote "nothing
//    held for this person" while the request closed as COMPLETED with the
//    safeguarding note still in it. No mistake by anybody was needed: one
//    transient error on this one step in run 1 is enough, because the walk
//    carries on and the parent's step still cuts the link. THE TEST BELOW USED
//    TO ASSERT THAT BEHAVIOUR AS CORRECT - `$saysClearAfterwards === false` -
//    which is why nothing caught it.
//
//    Version 3 asks all three questions, and each is checked here with ONE
//    variable changed from the case beside it.
//
// No `setAccessible()`: it has had no effect since PHP 8.1 and is deprecated
// in 8.5, where it prints a notice on every run.
$guardAsk = new ReflectionMethod(GdprEraser::class, 'whyParentLookUpUnsafe');
$markNow  = (int) (ge_one('SELECT COALESCE(MAX(auditID), 0) AS n FROM tblErasureAudit WHERE requestID = ?', 'i', [REQ_CARE])['n'] ?? 0);
$runMark  = new ReflectionProperty(GdprEraser::class, 'runStartedAfterAuditId');

// 🧪 Two made-up table names, so these lines cannot be confused with any real
//    step's. The guard reads the audit trail and nothing else, so a hand-made
//    trail is a fair test of it - and it is the ONLY way to reach the
//    earlier-run states, which a correctly ordered run never produces.
//    The planted DETAILS matter as much as the action: the guard tells this
//    instruction's own lines from another instruction's for the same table by
//    the "matched through" sentence, so a planted line that is meant to COUNT
//    has to carry it, exactly as the portal writes it.
$plantAudit = static function (string $action, string $table, string $details = 'planted by the self-test') use ($mysqli): int {
    $stmt = $mysqli->prepare(
        'INSERT INTO tblErasureAudit (requestID, action, tableName, recordKey, details, chainHash) '
        . 'VALUES (?, ?, ?, NULL, ?, ?)'
    );
    $req    = REQ_CARE;
    $hash   = str_repeat('0', 64);
    $stmt->bind_param('issss', $req, $action, $table, $details, $hash);
    $stmt->execute();
    $id = (int) $mysqli->insert_id;
    $stmt->close();

    return $id;
};
// The real instruction's four names, so case 2 and case 3 read the REAL audit
// lines this run wrote.
$realVia    = ['childCol' => 'caseID', 'parent' => 'tblCareCase', 'parentKey' => 'caseID', 'personCol' => 'personUserID'];
$plantedVia = ['childCol' => 'zzKey', 'parent' => 'tblZzPlantedParent', 'parentKey' => 'zzKey', 'personCol' => 'zzPersonID'];
$orderedVia = ['childCol' => 'zzKey', 'parent' => 'tblZzOrderedParent', 'parentKey' => 'zzKey', 'personCol' => 'zzPersonID'];
$failedVia  = ['childCol' => 'zzKey', 'parent' => 'tblZzFailedParent', 'parentKey' => 'zzKey', 'personCol' => 'zzPersonID'];
$markerFor  = static fn (array $via): string => 'matched through `' . $via['parent'] . '`.`' . $via['personCol'] . '`';

// Case 1: the parent has never been touched. Always safe.
$runMark->setValue(null, 0);
$untouched = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblCareVisit', ['childCol' => 'caseID', 'parent' => 'tblNoSuchParentTable', 'parentKey' => 'caseID', 'personCol' => 'personUserID']);

// Case 2: the parent was changed EARLIER IN THIS RUN - an ordering mistake.
//         Every `tblCareCase` line of this request reads as "this run" when the
//         mark is 0.
$withinRun = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblCareVisit', $realVia);

// Case 3: an EARLIER run changed the parent, and this step HAD already
//         answered while the link was intact. That is what the real run just
//         did - the child's line comes first - so it must be allowed.
$runMark->setValue(null, $markNow);
$earlierRunButDone = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblCareVisit', $realVia);

// Case 4: an EARLIER run changed the parent and this step NEVER answered while
//         the link was intact. THE FAULT VERSION 2 ALLOWED. One variable apart
//         from case 5: the order of the two planted lines.
$plantAudit('anonymise', 'tblZzPlantedParent');
$plantAudit('none', 'tblZzPlantedChild', 'nothing held for this person (' . $markerFor($plantedVia) . ')');
$runMark->setValue(null, (int) (ge_one('SELECT COALESCE(MAX(auditID), 0) AS n FROM tblErasureAudit WHERE requestID = ?', 'i', [REQ_CARE])['n'] ?? 0));
$earlierRunNeverDone = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblZzPlantedChild', $plantedVia);

// Case 5: the SAME two lines in the other order - the child answered BEFORE
//         the link went - so the answer stands and the step is allowed.
$plantAudit('none', 'tblZzOrderedChild', 'nothing held for this person (' . $markerFor($orderedVia) . ')');
$plantAudit('anonymise', 'tblZzOrderedParent');
$runMark->setValue(null, (int) (ge_one('SELECT COALESCE(MAX(auditID), 0) AS n FROM tblErasureAudit WHERE requestID = ?', 'i', [REQ_CARE])['n'] ?? 0));
$earlierRunAnsweredFirst = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblZzOrderedChild', $orderedVia);

// Case 6: the SAME shape as case 5 - this step's table has a line written
//         BEFORE the link went - except that the line belongs to a DIFFERENT
//         instruction for that table, so it says nothing about whether THIS
//         one ran. `tblCareVisit` really does carry three instructions, so
//         this is the shape, not a contrivance. It must still refuse.
$plantAudit('anonymise', 'tblZzOtherChild', 'the two workers were detached');
$plantAudit('anonymise', 'tblZzOtherParent');
$runMark->setValue(null, (int) (ge_one('SELECT COALESCE(MAX(auditID), 0) AS n FROM tblErasureAudit WHERE requestID = ?', 'i', [REQ_CARE])['n'] ?? 0));
$earlierRunOtherInstruction = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblZzOtherChild', ['childCol' => 'zzKey', 'parent' => 'tblZzOtherParent', 'parentKey' => 'zzKey', 'personCol' => 'zzPersonID']);

// Case 7: this step's OWN line, carrying the right "matched through" sentence,
//         written BEFORE the link went - but its action is `failed`. That is
//         what a PROBE failure writes, and its details BEGIN "could not look
//         for this person (matched through ...)", so it carries the
//         discriminator and sits in the right place. It must NOT count as the
//         step having answered: counting it allows run 2 to look, find
//         nothing, and close the request as completed with the note still in
//         it. One variable apart from case 5: the action word.
$plantAudit('failed', 'tblZzFailedChild', 'could not look for this person (' . $markerFor($failedVia) . '): the server went away');
$plantAudit('anonymise', 'tblZzFailedParent');
$runMark->setValue(null, (int) (ge_one('SELECT COALESCE(MAX(auditID), 0) AS n FROM tblErasureAudit WHERE requestID = ?', 'i', [REQ_CARE])['n'] ?? 0));
$earlierRunOnlyFailed = (string) $guardAsk->invoke(null, $mysqli, REQ_CARE, 'tblZzFailedChild', $failedVia);

$runMark->setValue(null, 0);

ge_ok('the guard allows a look-up whose parent nothing has touched',
    $untouched === '', $untouched);

ge_ok('the guard refuses, and names the order, when the parent was changed earlier in THIS run',
    $withinRun !== '' && str_contains($withinRun, 'earlier in this same run') === true
    && str_contains($withinRun, 'must come BEFORE') === true,
    $withinRun);

ge_ok('the guard allows the step on a LATER run when it had already answered while the link was intact (version 1 refused this for ever, so the request could never be completed)',
    $earlierRunButDone === '', $earlierRunButDone);

ge_ok('THE VERSION 2 FAULT: when an EARLIER run took the link away and this step never answered while it was intact, the guard REFUSES and says the rows need checking by hand - it does not allow a look-up that would report "nothing held"',
    $earlierRunNeverDone !== ''
    && str_contains($earlierRunNeverDone, 'EARLIER run') === true
    && str_contains($earlierRunNeverDone, 'checked by hand') === true,
    $earlierRunNeverDone);

ge_ok('and the SAME two lines in the opposite order are allowed, so the refusal above turns on WHEN this step answered and not merely on a line existing',
    $earlierRunAnsweredFirst === '', $earlierRunAnsweredFirst);

ge_ok('a line written by a DIFFERENT instruction for the same table does NOT count as this step having answered: the guard tells them apart by the "matched through" sentence, because all three of `tblCareVisit`\'s instructions write the same table name',
    $earlierRunOtherInstruction !== ''
    && str_contains($earlierRunOtherInstruction, 'EARLIER run') === true,
    $earlierRunOtherInstruction);

ge_ok('a `failed` line of this step\'s OWN does NOT count as it having answered, although it carries the same "matched through" sentence and sits before the link went: a probe that could not run proves nothing about what the rows held, and counting it would let a later run report "nothing held" over a note that is still there',
    $earlierRunOnlyFailed !== ''
    && str_contains($earlierRunOnlyFailed, 'EARLIER run') === true
    && str_contains($earlierRunOnlyFailed, 'checked by hand') === true,
    $earlierRunOnlyFailed);

// 📏 WHAT THIS DOES AND DOES NOT CHECK, because its first version claimed more
//    than it could do. It reads the sentence the GUARD RETURNS and asserts it
//    ends in a whole word. It CANNOT see truncation, because the cut that
//    caused #709 is applied by the CALLER when it writes the audit line, and no
//    value here changes when that happens - putting `mb_substr(..., 0, 250)`
//    back around the audit call left this green. The source pin in section 8d
//    of the coverage test is what guards the cut; this guards the sentence.
ge_ok('each refusal the guard returns ends in a whole word rather than mid-identifier (the shape of #709; the CUT itself is pinned in the coverage test, because it is applied by the caller and is invisible here)',
    str_ends_with($withinRun, '`') === false
    && str_ends_with($earlierRunNeverDone, '`') === false
    && str_ends_with($withinRun, 'table') === true
    && str_ends_with($earlierRunNeverDone, 'hand') === true,
    json_encode(['ordering' => $withinRun, 'earlier run' => $earlierRunNeverDone]));

// =============================================================================
ge_section('20', 'The change history ABOUT the person is emptied, and nobody else\'s is (#707)');
// =============================================================================
// 🧠 WHY THIS SECTION EXISTS. `tblAuditTrail.userID` is the ACTOR. The record
//    that was CHANGED is named by a pair, `(tableName, recordID)`, with no
//    account column at all — so a row saying "somebody edited tblUsers id N"
//    matched nothing any instruction could look at, and was reachable by
//    NOTHING. It holds the whole new row for a creation and the whole old row
//    for a deletion, so a change to somebody's own account wrote their name,
//    e-mail, telephone and home address into it.
//
// 🛑 THE CHECK THAT MATTERS MOST IS THE THIRD-PARTY ONE. The obvious shortcut
//    — adding these columns to the ordinary instruction's `nullCols` — matches
//    `userID`, so it would empty the before-and-after of every change this
//    person made to OTHER PEOPLE'S records. That is the #709 shape exactly:
//    the easy route reaches third parties and misses the subject. The fourth
//    row below exists to fail if anybody ever takes it.
ge_user(P_AUDIT, 'Ada Audit', 'ada.audit@selftest.invalid');
ge_user(P_AUDIT_2, 'Bob Bystander', 'bob.bystander@selftest.invalid');

/** Put one row in the change history and return its number. */
$auditInsert = static function (?int $actor, string $table, int $record, string $action, ?string $old, ?string $new, ?string $set) use ($mysqli): int {
    $stmt = $mysqli->prepare(
        'INSERT INTO tblAuditTrail (siteID, userID, tableName, recordID, action, oldValue, newValue, changeSet, ipAddress) '
        . 'VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $ip = '203.0.113.77';
    $stmt->bind_param('isisssss', $actor, $table, $record, $action, $old, $new, $set, $ip);
    $stmt->execute();
    $id = (int) $mysqli->insert_id;
    $stmt->close();

    return $id;
};
$readAudit = static function (int $id) use ($mysqli): ?array {
    return ge_one('SELECT userID, tableName, recordID, action, oldValue, newValue, changeSet, ipAddress FROM tblAuditTrail WHERE auditID = ?', 'i', [$id]);
};

$adaDetails = '{"fullName":"Ada Audit","emailAddress":"ada.audit@selftest.invalid","phoneNumber":"07700 900123","displayAddress":"4 Audit Lane, Cambridge"}';
// 1. A change to Ada's OWN account, made by an administrator. Nothing on this
//    row names Ada except the (tableName, recordID) pair.
$aboutAda   = $auditInsert(ADMIN, 'tblUsers', P_AUDIT, 'update', $adaDetails, '{"fullName":"Ada Audit"}', '{"phoneNumber":{"old":"07700 900123","new":null}}');
// 2. A change to one of Ada's MEMBERSHIPS, found only by looking her
//    tblUserSites rows up — which the catalogue walk DELETES, so this row is
//    what proves the step runs before the walk.
// ge_user() does NOT create a membership, so one is made here on purpose. The
// first version of this section looked one up and got nothing, so `recordID`
// was 0 and the check failed loudly — which is the right way round, but it is
// worth knowing that this row has to be built rather than assumed.
$adaMembership = ge_insert('tblUserSites', ['userID' => P_AUDIT], ['siteID' => 1, 'isActive' => 1]);
// ge_insert() answers {table, key}; the key is the row's primary key by name,
// NOT an `id` field. Asking for ['id'] gave 0, the audit row was written
// against record 0, and the check failed loudly — which is the right way
// round, but worth the line so nobody repeats it.
$adaSite    = (int) ($adaMembership['key']['userSiteID'] ?? 0);
$aboutAdaSite = $auditInsert(ADMIN, 'tblUserSites', $adaSite, 'create', null, '{"userID":' . P_AUDIT . ',"siteID":1}', null);
// 3. A change to SOMEBODY ELSE's account. Must survive whole.
$aboutBob   = $auditInsert(ADMIN, 'tblUsers', P_AUDIT_2, 'update', '{"fullName":"Bob Bystander","phoneNumber":"07700 900999"}', '{"fullName":"Bob Bystander"}', null);
// 4. A change ADA MADE to somebody else's record. The values here are Bob's,
//    not Ada's, so they must survive — see the note at the top of the section.
$adaChangedBob = $auditInsert(P_AUDIT, 'tblUsers', P_AUDIT_2, 'update', '{"displayBio":"Bob helps with the minibus."}', '{"displayBio":""}', null);

ge_request(REQ_AUDIT, P_AUDIT, 'ada.audit@selftest.invalid', 'Ada Audit', 'processing');
$resultAudit = ge_execute(REQ_AUDIT, P_AUDIT);

$rowAda      = $readAudit($aboutAda);
$rowAdaSite  = $readAudit($aboutAdaSite);
$rowBob      = $readAudit($aboutBob);
$rowAdaDidIt = $readAudit($adaChangedBob);

$valuesGone = static fn (?array $r): bool => is_array($r) === true
    && $r['oldValue'] === null && $r['newValue'] === null && $r['changeSet'] === null;

ge_ok('A ROW ABOUT THE PERSON\'S OWN ACCOUNT LOSES ITS RECORDED VALUES: the before, the after and the set of changes are all empty, so the name, e-mail, telephone and home address that a change to an account writes into the history are gone',
    is_array($resultAudit) === true && $resultAudit['failed'] === 0 && $valuesGone($rowAda) === true,
    json_encode(['the run' => is_array($resultAudit) === true ? ['failed' => $resultAudit['failed']] : (string) $resultAudit, 'row' => $rowAda]));

ge_ok('AND THE ROW IS STILL AN AUDIT RECORD: which table, which record and what kind of change are exactly as they were, so the history still shows the account WAS changed',
    is_array($rowAda) === true && $rowAda['tableName'] === 'tblUsers'
    && (int) $rowAda['recordID'] === P_AUDIT && $rowAda['action'] === 'update',
    json_encode($rowAda));

ge_ok('A ROW ABOUT ONE OF THEIR MEMBERSHIPS IS REACHED TOO, which only works because the step runs BEFORE the walk that deletes those membership rows (#709\'s ordering trap in a new place)',
    $valuesGone($rowAdaSite) === true,
    json_encode(['membership row' => $rowAdaSite, 'the userSiteID it was found by' => $adaSite]));

ge_ok('SOMEBODY ELSE\'S HISTORY IS UNTOUCHED: a change to another person\'s account keeps every recorded value',
    is_array($rowBob) === true && $rowBob['oldValue'] !== null && $rowBob['newValue'] !== null
    && str_contains((string) $rowBob['oldValue'], '07700 900999') === true,
    json_encode($rowBob));

ge_ok('THE ONE THAT CATCHES THE EASY MISTAKE: a change the erased person MADE to somebody else\'s record keeps its values. Emptying by `userID` would wipe these — third-party audit data — and still miss every row above',
    is_array($rowAdaDidIt) === true && $rowAdaDidIt['oldValue'] !== null
    && str_contains((string) $rowAdaDidIt['oldValue'], 'minibus') === true,
    json_encode($rowAdaDidIt));

ge_ok('and the actor link on that row IS cut, which is the ordinary instruction still doing its own job alongside the new step',
    is_array($rowAdaDidIt) === true && $rowAdaDidIt['userID'] === null && $rowAdaDidIt['ipAddress'] === null,
    json_encode($rowAdaDidIt));

// Running again must change nothing AND SAY SO. The first version of this
// check asserted only that no exception was thrown, which is not what its
// label claims — an independent check pointed that out. It now reads the
// second run's own audit line and the rows, which is the honesty being
// claimed.
$linesBeforeSecondRun = count(ge_audit(REQ_AUDIT));
$again      = ge_execute(REQ_AUDIT, P_AUDIT);
$secondRun  = array_slice(ge_audit(REQ_AUDIT), $linesBeforeSecondRun);
$secondLine = null;
foreach ($secondRun as $line) {
    if ((string) $line['tableName'] === 'tblAuditTrail') {
        $secondLine = $line;
        break;
    }
}
ge_ok('running the request again empties nothing a second time, and the line it writes SAYS nothing was held rather than claiming a count it did not earn',
    ($again instanceof Throwable) === false
    && is_array($secondLine) === true
    && (string) $secondLine['action'] === 'none'
    && $secondLine['recordKey'] === null
    // and the rows really are still as the first run left them
    && $valuesGone($readAudit($aboutAda)) === true
    && $valuesGone($readAudit($aboutAdaSite)) === true
    && is_array($readAudit($adaChangedBob)) === true
    && $readAudit($adaChangedBob)['oldValue'] !== null,
    json_encode(['the run' => is_array($again) === true ? ['failed' => $again['failed']] : (string) $again,
        'its change-history line' => $secondLine,
        'the third party is still whole' => $readAudit($adaChangedBob)['oldValue'] !== null]));

ge_section('21', 'A request whose only remaining work is work done by hand can be finished (#710)');
// =============================================================================
// 🧠 WHY THIS SECTION EXISTS. #709 gave the routine a step that can refuse
//    PERMANENTLY and CORRECTLY: once an earlier run has cut the link a
//    parent-matched step looks through, no number of further runs will reach
//    those rows, and saying so beats writing "nothing held for this person"
//    over a safeguarding note that is still there.
//
//    But `execute()` closes a request only when NOTHING failed, so such a
//    request could never be closed — and never cancelled either, because
//    `runHasChangedAnything()` is correctly true. An administrator who had done
//    exactly the right thing was left with a request reading as unfinished for
//    ever, and no action that resolved it.
//
// 🛑 THE CHECK THAT MATTERS IS THE THIRD ONE. `finishByHand()` must NOT close a
//    request that also failed for a recoverable reason, because "run it again"
//    is still the right answer for that one — and closing would bury it. The
//    design makes that the only way through: it RUNS the request and closes
//    only if every single failure of that run is permanent.
// =============================================================================

// 🅰️ A request with nothing wrong with it. Pressing "dealt with by hand" on one
//    of these must report that it simply finished, and must NOT claim anybody
//    did work outside the portal.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_HAND_A, 'Hana Handa', 'hana.handa@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_HAND_A, P_HAND_A, 'hana.handa@selftest.invalid', 'Hana Handa', 'processing');
$handA = GdprEraser::finishByHand(REQ_HAND_A, P_HAND_A, ADMIN);
$handALines = array_values(array_filter(
    ge_audit(REQ_HAND_A),
    static fn (array $l): bool => (string) $l['action'] === 'by hand'
));
ge_ok('a request with no failures is reported as having finished normally, and NOTHING is recorded as done by hand',
    $handA['done'] === true
    && $handA['outcome'] === 'finished-normally'
    && $handA['failed'] === 0
    && $handALines === [],
    json_encode(['answer' => $handA, 'by-hand lines' => $handALines]));

// 🅱️ A request whose ONLY failure is the permanent one. The state is built the
//    way section 19 builds its earlier-run cases — by planting the audit trail,
//    because a correctly ordered run never produces it: the parent changed by
//    an EARLIER run, and this step never having answered while the link was
//    intact.
ge_user(P_HAND_B, 'Hugo Handa', 'hugo.handa@selftest.invalid');
$handBCase  = ge_linked('tblCareCase', ['personUserID' => P_HAND_B, 'openedByID' => D],
    ['siteID' => 1, 'summary' => 'Hugo is unwell']);
$handBVisit = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($handBCase), 'notes' => 'Hugo asked that this not be written down.']);
ge_request(REQ_HAND_B, P_HAND_B, 'hugo.handa@selftest.invalid', 'Hugo Handa', 'processing');
// The parent, changed by an earlier run of THIS request. `auditID` below every
// line this run will write, which is what makes it "an earlier run".
ge_q(
    'INSERT INTO tblErasureAudit (requestID, action, tableName, recordKey, details, chainHash) '
    . 'VALUES (?, ?, ?, NULL, ?, ?)',
    'issss',
    [REQ_HAND_B, 'anonymise', 'tblCareCase', 'planted: an earlier run cut the link', str_repeat('0', 64)]
);
$handB = GdprEraser::finishByHand(REQ_HAND_B, P_HAND_B, ADMIN);
$handBStatus = (string) (ge_one('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_HAND_B])['status'] ?? '');
$handBLine   = null;
foreach (ge_audit(REQ_HAND_B) as $line) {
    if ((string) $line['action'] === 'by hand') {
        $handBLine = $line;
    }
}
$handBCompleted = null;
foreach (ge_audit(REQ_HAND_B) as $line) {
    if ((string) $line['action'] === 'completed') {
        $handBCompleted = $line;
    }
}
// 🧷 THE `completed` LINE'S OWN WORDING, pinned because it was pinned by
//    NOTHING. Calling closeRequest() with 0 instead of the failure count left
//    all 262 checks green while the sealed trail said "All 230 steps ran and
//    none failed" about a request closed after work done by hand — the plain
//    untruth this feature exists to stop, in the one record nobody can correct
//    afterwards. An independent check planted exactly that.
ge_ok('the `completed` line does NOT claim none failed, and says the work was done outside the portal',
    is_array($handBCompleted) === true
    && str_contains((string) $handBCompleted['details'], 'none failed') === false
    && str_contains((string) $handBCompleted['details'], 'dealt with outside the portal') === true,
    json_encode($handBCompleted));

ge_ok('a request whose every failure is permanent IS closed, and the line names the administrator and the step',
    $handB['done'] === true
    && $handB['outcome'] === 'closed-by-hand'
    && $handB['failed'] > 0
    && count($handB['handWorkOnly']) === $handB['failed']
    && $handBStatus === 'completed'
    && is_array($handBLine) === true
    && str_contains((string) $handBLine['details'], 'administrator #' . ADMIN) === true
    && str_contains((string) $handBLine['details'], 'tblCareVisit') === true,
    json_encode(['answer' => $handB, 'status' => $handBStatus, 'line' => $handBLine]));

// 🅲 THE DECISIVE CASE. The same permanent refusal, PLUS one step made to fail
//    for a reason a later run could clear. It must NOT be closed, and nothing
//    may be recorded as done by hand — otherwise the recoverable failure is
//    buried under a closed request.
ge_user(P_HAND_C, 'Hilda Handa', 'hilda.handa@selftest.invalid');
$handCCase  = ge_linked('tblCareCase', ['personUserID' => P_HAND_C, 'openedByID' => D],
    ['siteID' => 1, 'summary' => 'Hilda is unwell']);
$handCVisit = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($handCCase), 'notes' => 'Hilda spoke about her family.']);
// A row for the step that is made to fail below, so that step has work to do.
// The feed comes first: `tblExternalFeedRuns.feedID` has a foreign key, and
// letting the helper invent a number for it fails the constraint.
// 🪤 THE COLUMN IS `triggeredByID`, not `startedByID`. A first version named the
//    wrong one, so the row was nobody's, the step matched nothing, the trigger
//    never fired and there was no second failure — and the check went green
//    reporting "closed-by-hand", which is the very thing it exists to forbid.
//    The catalogue entry names the column; read it rather than guessing.
$handCFeed = ge_linked('tblExternalFeeds', ['createdByID' => D], ['siteID' => 1, 'isActive' => 1]);
ge_linked('tblExternalFeedRuns', ['triggeredByID' => P_HAND_C], ['siteID' => 1, 'feedID' => ge_id($handCFeed)]);
ge_request(REQ_HAND_C, P_HAND_C, 'hilda.handa@selftest.invalid', 'Hilda Handa', 'processing');
ge_q(
    'INSERT INTO tblErasureAudit (requestID, action, tableName, recordKey, details, chainHash) '
    . 'VALUES (?, ?, ?, NULL, ?, ?)',
    'issss',
    [REQ_HAND_C, 'anonymise', 'tblCareCase', 'planted: an earlier run cut the link', str_repeat('0', 64)]
);
// One ordinary step made to fail, the way section 6 does it.
ge_trigger('selftest_gdpr_hand_fail', "CREATE TRIGGER `selftest_gdpr_hand_fail` BEFORE UPDATE ON `tblExternalFeedRuns` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: this update was made to fail'");
$handC = GdprEraser::finishByHand(REQ_HAND_C, P_HAND_C, ADMIN);
ge_dropTrigger('selftest_gdpr_hand_fail');
$handCStatus = (string) (ge_one('SELECT status FROM tblErasureRequest WHERE requestID = ?', 'i', [REQ_HAND_C])['status'] ?? '');
$handCLines  = array_values(array_filter(
    ge_audit(REQ_HAND_C),
    static fn (array $l): bool => (string) $l['action'] === 'by hand'
));
ge_ok('A REQUEST THAT ALSO FAILED FOR A RECOVERABLE REASON IS NOT CLOSED, and nothing is recorded as done by hand',
    $handC['done'] === false
    && $handC['outcome'] === 'other-failures'
    && $handC['failed'] > count($handC['handWorkOnly'])
    && $handCStatus === 'pending_review'
    && $handCLines === [],
    json_encode(['answer' => $handC, 'status' => $handCStatus, 'by-hand lines' => $handCLines]));

ge_ok('and the permanent refusal really was among its failures, so the case is not passing because nothing was permanent',
    count($handC['handWorkOnly']) > 0
    && array_key_exists('tblCareVisit', $handC['handWorkOnly']) === true,
    json_encode($handC['handWorkOnly']));

// 🅳 THE ADMINISTRATOR IS THE PERSON BEING ERASED. Same shape as case B, with
//    one difference: the person pressing the button is the person the request
//    is about, which is an ordinary thing to happen because somebody may ask
//    for their own account to be erased and still be an administrator while it
//    is being done.
//
// 🧷 WHY THIS CHECK EXISTS AT ALL. The guard that leaves the number out was
//    pinned by NOTHING. An independent check removed it and all 263 checks
//    stayed green, because cases A, B and C all use an ADMIN who is never the
//    person being erased — a fixture in which the guard's condition can never
//    be true. `tblErasureAudit` is deliberately absent from the personal-data
//    catalogue (#510 rule 7d) and is NEVER erased, so writing the number here
//    would put it back permanently, in the one record that cannot be corrected
//    afterwards: the erasure would undo itself.
//
//    It checks BOTH halves. The number must not be there, AND the line must
//    still say the work was done by hand and name the step — a guard that
//    stopped writing the line at all would otherwise pass.
ge_user(P_HAND_D, 'Hamish Handa', 'hamish.handa@selftest.invalid');
$handDCase  = ge_linked('tblCareCase', ['personUserID' => P_HAND_D, 'openedByID' => D],
    ['siteID' => 1, 'summary' => 'Hamish is unwell']);
$handDVisit = ge_linked('tblCareVisit', ['visitedByID' => D, 'followUpAssignedToID' => D],
    ['caseID' => ge_id($handDCase), 'notes' => 'Hamish spoke in confidence.']);
ge_request(REQ_HAND_D, P_HAND_D, 'hamish.handa@selftest.invalid', 'Hamish Handa', 'processing');
ge_q(
    'INSERT INTO tblErasureAudit (requestID, action, tableName, recordKey, details, chainHash) '
    . 'VALUES (?, ?, ?, NULL, ?, ?)',
    'issss',
    [REQ_HAND_D, 'anonymise', 'tblCareCase', 'planted: an earlier run cut the link', str_repeat('0', 64)]
);
// The third argument is who pressed the button: the person being erased.
$handD     = GdprEraser::finishByHand(REQ_HAND_D, P_HAND_D, P_HAND_D);
$handDLine = null;
foreach (ge_audit(REQ_HAND_D) as $line) {
    if ((string) $line['action'] === 'by hand') {
        $handDLine = $line;
    }
}
$handDDetails = (string) ($handDLine['details'] ?? '');
ge_ok('an administrator closing THEIR OWN request is not named by number in the sealed trail, and the line still records the hand work',
    $handD['done'] === true
    && $handD['outcome'] === 'closed-by-hand'
    && is_array($handDLine) === true
    && str_contains($handDDetails, (string) P_HAND_D) === false
    && str_contains($handDDetails, 'administrator #') === false
    && str_contains($handDDetails, 'they are the person being erased') === true
    && str_contains($handDDetails, 'tblCareVisit') === true,
    json_encode(['answer' => $handD, 'line' => $handDLine]));

// =============================================================================
ge_section('22', 'A small group\'s meeting places: erasing a HOST empties only their own home; erasing whoever typed it in empties nothing (#809; D-122, D-123, D-124, D-128)');
// =============================================================================
// 🏠 WHY THIS SECTION EXISTS. A small group's meeting place is its NAMED HOST's
//    home (D-124). A leader usually types members' homes in, so the person who
//    TYPED a place (`placeEnteredByID`) is often not the person whose home it
//    is (`hostUserID`). Erasing the host must empty THAT host's place (D-122,
//    as D-124 amends it) and nobody else's; erasing the leader who typed both
//    homes in must empty NOTHING, because neither home is theirs; and a place
//    marked "not anybody's home" (D-128) has no host, so no erasure touches it.
//
// 🛑 The easy mistake is to empty the address on `placeEnteredByID` — that
//    would wipe two members' homes because a leader asked to be forgotten, and
//    miss nobody's own. Step 1 below exists to fail if anybody ever does that.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_HOST_A, 'Hester Host', 'hester.host@selftest.invalid');
ge_user(P_HOST_B, 'Bram Host', 'bram.host@selftest.invalid');
ge_user(P_LEADER_SG, 'Lena Leader', 'lena.leader@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_q("INSERT INTO `tblSmallGroups` (`groupID`, `siteID`, `groupName`, `groupSlug`, `addressLine1`, `city`, `postcode`, `countryCode`, "
    . "`latitude`, `longitude`, `what3words`, `placeEnteredByID`, `hostUserID`, `placeMapAgreed`, `notAHome`) "
    . "VALUES (?, 1, 'Selftest Hosts Group', 'selftest-hosts-group', '1 Usual Road', 'Cambridge', 'CB1 1UU', 'GB', 52.1, 0.1, "
    . "'usual.road.home', ?, ?, 1, 0)", 'iii', [SG_HOSTS, P_LEADER_SG, P_HOST_A]);
// A second group whose usual place is marked "not anybody's home": a hall.
ge_q("INSERT INTO `tblSmallGroups` (`groupID`, `siteID`, `groupName`, `groupSlug`, `addressLine1`, `city`, `countryCode`, "
    . "`latitude`, `longitude`, `placeEnteredByID`, `hostUserID`, `placeMapAgreed`, `notAHome`) "
    . "VALUES (?, 1, 'Selftest Hall Group', 'selftest-hall-group', '9 Hall Square', 'Cambridge', 'GB', 52.2, 0.2, ?, NULL, 0, 1)",
    'ii', [SG_HALL, P_LEADER_SG]);
$addHome = static function (string $label, string $line1, ?int $host, int $mark) use ($mysqli): int {
    ge_q("INSERT INTO `tblSmallGroupPlaces` (`siteID`, `groupID`, `placeLabel`, `addressLine1`, `city`, `postcode`, `countryCode`, "
        . "`latitude`, `longitude`, `hostUserID`, `placeEnteredByID`, `placeMapAgreed`, `notAHome`) "
        . "VALUES (1, ?, ?, ?, 'Cambridge', 'CB2 2HH', 'GB', 52.3, 0.3, ?, ?, ?, ?)",
        'issiiii', [SG_HOSTS, $label, $line1, $host, P_LEADER_SG, $host !== null ? 1 : 0, $mark]);

    return (int) $mysqli->insert_id;
};
$homeA = $addHome('Hester home', '2 Alpha Road', P_HOST_A, 0);
$homeB = $addHome('Bram home', '3 Beta Road', P_HOST_B, 0);
$hallP = $addHome('Parish hall', '4 Hall Lane', null, 1);
ge_q("INSERT INTO `tblSmallGroupMeetings` (`siteID`, `groupID`, `meetingDate`, `placeID`) VALUES (1, ?, '2026-10-01', ?)", 'ii', [SG_HOSTS, $homeA]);
$groupRow = static fn (int $id): ?array => ge_one('SELECT `addressLine1`, `city`, `postcode`, `countryCode`, `latitude`, `what3words`, '
    . '`hostUserID`, `placeEnteredByID`, `placeMapAgreed`, `notAHome` FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [$id]);
$homeRow  = static fn (int $id): ?array => ge_one('SELECT `placeLabel`, `addressLine1`, `city`, `postcode`, `countryCode`, `latitude`, '
    . '`hostUserID`, `placeEnteredByID`, `placeMapAgreed`, `notAHome`, `isActive` FROM `tblSmallGroupPlaces` WHERE `placeID` = ?', 'i', [$id]);
$snapshot = static fn (): array => ['group' => $groupRow(SG_HOSTS), 'hall group' => $groupRow(SG_HALL),
    'A' => $homeRow($homeA), 'B' => $homeRow($homeB), 'hall' => $homeRow($hallP)];
$withoutTypist = static function (array $snap): array {
    foreach ($snap as $k => $row) {
        if (is_array($row) === true) {
            unset($snap[$k]['placeEnteredByID']);
        }
    }

    return $snap;
};

// ---- 1. The LEADER who typed every place in asks to be erased ---------------
$beforeLeader = $snapshot();
ge_request(REQ_LEADER_SG, P_LEADER_SG, 'lena.leader@selftest.invalid', 'Lena Leader', 'processing');
$leaderRun   = ge_execute(REQ_LEADER_SG, P_LEADER_SG);
$afterLeader = $snapshot();
ge_ok('ERASING THE LEADER WHO TYPED BOTH HOMES IN EMPTIES NOTHING: every address, host and agreement is exactly as it was, on the usual place, both homes and the hall',
    is_array($leaderRun) === true && $leaderRun['failed'] === 0 && $withoutTypist($afterLeader) === $withoutTypist($beforeLeader),
    json_encode(['the run' => is_array($leaderRun) === true ? ['failed' => $leaderRun['failed']] : (string) $leaderRun,
        'before' => $withoutTypist($beforeLeader), 'after' => $withoutTypist($afterLeader)]));
ge_ok('...and the leader\'s link as the person who typed them in IS cut, everywhere',
    $afterLeader['group']['placeEnteredByID'] === null && $afterLeader['hall group']['placeEnteredByID'] === null
    && $afterLeader['A']['placeEnteredByID'] === null && $afterLeader['B']['placeEnteredByID'] === null
    && $afterLeader['hall']['placeEnteredByID'] === null, json_encode($afterLeader));

// ---- 2. ONE HOST asks to be erased -----------------------------------------
ge_request(REQ_HOST_A, P_HOST_A, 'hester.host@selftest.invalid', 'Hester Host', 'processing');
$hostRun   = ge_execute(REQ_HOST_A, P_HOST_A);
$afterHost = $snapshot();
$g = $afterHost['group'];
ge_ok('ERASING A HOST EMPTIES THEIR USUAL MEETING PLACE: the address, map position and what3words are gone, the host and the agreement are cleared, and the country (which cannot be empty) stays',
    is_array($hostRun) === true && $hostRun['failed'] === 0
    && $g['addressLine1'] === null && $g['city'] === null && $g['postcode'] === null && $g['latitude'] === null && $g['what3words'] === null
    && $g['hostUserID'] === null && (int) $g['placeMapAgreed'] === 0 && $g['countryCode'] === 'GB',
    json_encode(['the run' => is_array($hostRun) === true ? ['failed' => $hostRun['failed']] : (string) $hostRun, 'group' => $g]));
ge_ok('...the GROUP itself stays', ge_one('SELECT 1 AS `x` FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [SG_HOSTS]) !== null);
$a = $afterHost['A'];
ge_ok('...and THEIR listed home is emptied too — name, address, position, host and agreement — and taken off the group\'s list; the row stays',
    is_array($a) === true && $a['placeLabel'] === null && $a['addressLine1'] === null && $a['city'] === null && $a['latitude'] === null
    && $a['countryCode'] === null && $a['hostUserID'] === null && (int) $a['placeMapAgreed'] === 0 && (int) $a['isActive'] === 0, json_encode($a));
ge_ok('ONE HOST\'S ERASURE NEVER TOUCHES ANOTHER\'S HOME: the other host\'s home is exactly as it was',
    $afterHost['B'] === $afterLeader['B'] && $afterHost['B']['addressLine1'] === '3 Beta Road' && (int) $afterHost['B']['hostUserID'] === P_HOST_B
    && (int) $afterHost['B']['placeMapAgreed'] === 1, json_encode($afterHost['B']));
ge_ok('A PLACE MARKED "NOT ANYBODY\'S HOME" HAS NO HOST, SO NO ERASURE EMPTIES IT: the listed hall and the hall group\'s usual place are untouched, still marked',
    $afterHost['hall'] === $afterLeader['hall'] && (int) $afterHost['hall']['notAHome'] === 1 && $afterHost['hall']['addressLine1'] === '4 Hall Lane'
    && $afterHost['hall group'] === $afterLeader['hall group'] && (int) $afterHost['hall group']['notAHome'] === 1,
    json_encode(['hall' => $afterHost['hall'], 'hall group' => $afterHost['hall group']]));
ge_ok('a meeting held in the erased host\'s home still points at that (now empty) place, so it reads "a place no longer recorded", never "the usual place"',
    (int) (ge_one('SELECT `placeID` FROM `tblSmallGroupMeetings` WHERE `groupID` = ? AND `meetingDate` = ?', 'is', [SG_HOSTS, '2026-10-01'])['placeID'] ?? 0) === $homeA);


// =============================================================================
ge_section('23', 'A kept giving row an earlier run CLEARED: beside a live account it is worked out again; beside an emptied one nothing keeps the donor (#941)');
// =============================================================================
// 🧹 WHY THIS SECTION EXISTS. The keep step used to return at once for ANY
//    kept row that had been cleared, writing "Nothing was changed". A row is
//    cleared beside a LIVE account when a run that stopped before the account
//    was emptied is run again and finds nothing that needs the name any more
//    (step 4 of keepGivingRecordsAtSite()). If that run then stops again, the
//    person is still a member and may go on giving - and the next run left
//    every gift since carrying their account number, with no kept row to
//    say why and nothing that would ever clear it, and closed the request as
//    COMPLETED. The independent check of #703 round 9 measured it in a world
//    it built by hand (a giver kept 4 gifts naming them).
//
//    This section reaches that state with the REAL code and nothing written
//    by hand: two runs that stop at a second organisation (a planted fault,
//    as in section 14), and between them the organisation changing its rule
//    from "every gift" to "tax gifts only" - so the second run clears the row
//    while the account still names her.
//
//    The decision (keepGivingRecordsAtSite(), 1c): beside a live account the
//    row is worked out AGAIN FROM THE START, as a first run would, and kept
//    again on the same row if anything must be kept; beside an emptied
//    account the row stays cleared and any gift still carrying the number
//    loses it.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ([SITE_C1, SITE_C2] as $siteId) {
    ge_insert('tblSites', [], ['siteID' => $siteId, 'timezone' => 'Europe/London']);
}
$catC1 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_C1]));
$catC2 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_C2]));
ge_user(P_CL, 'Clara Cleared', 'clara.cleared@selftest.invalid');
$cl = [];
$cl['giftFirst'] = ge_gift(SITE_C1, P_CL, $ago(300), 1500, $catC1);   // no declaration: kept only while the rule is "every gift"
$cl['giftC2']    = ge_gift(SITE_C2, P_CL, $ago(200), 1600, $catC2);   // kept at the second organisation, which keeps every gift
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_setting(SITE_C1, GivingRetention::KEY_SCOPE, GivingRetention::SCOPE_ALL);
ge_setting(SITE_C2, GivingRetention::KEY_SCOPE, GivingRetention::SCOPE_ALL);
$keptCl    = static fn (int $siteId, int $donor): ?array => ge_one('SELECT * FROM `tblGivingKeptDonors` WHERE `siteID` = ? AND `donorID` = ?', 'ii', [$siteId, $donor]);
$donorCl   = static fn (array $gift): ?int => (static fn (?array $row): ?int => $row === null || $row['donorID'] === null ? null : (int) $row['donorID'])(ge_row($gift));
$accountCl = static fn (int $id): array => ge_one('SELECT `fullName`, `emailAddress`, `isActive` FROM `tblUsers` WHERE `userID` = ?', 'i', [$id]);
$statusCl  = static fn (int $requestId): string => (string) (ge_one('SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [$requestId])['status'] ?? '');
// The second organisation refuses its kept row, so every run stops there,
// AFTER the first organisation is dealt with and BEFORE the account is emptied.
ge_trigger('selftest_gdpr_stop_c2', 'CREATE TRIGGER `selftest_gdpr_stop_c2` BEFORE INSERT ON `tblGivingKeptDonors` FOR EACH ROW BEGIN '
    . 'IF NEW.`siteID` = ' . SITE_C2 . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'planted by the self-test'; END IF; END");

ge_request(REQ_CL, P_CL, 'clara.cleared@selftest.invalid', 'Clara Cleared', 'processing');
ge_q('UPDATE `tblErasureRequest` SET `siteID` = ? WHERE `requestID` = ?', 'ii', [SITE_C1, REQ_CL]);
$runCl1  = ge_execute(REQ_CL, P_CL);
$keptCl1 = $keptCl(SITE_C1, P_CL);
// The organisation narrows its rule. Today's rule is the one a run beside a
// live account sorts by, so nothing at the first organisation needs her name.
ge_setting(SITE_C1, GivingRetention::KEY_SCOPE, GivingRetention::SCOPE_RECEIPTED);
ge_q("UPDATE `tblErasureRequest` SET `status` = 'processing' WHERE `requestID` = ?", 'i', [REQ_CL]);
$runCl2  = ge_execute(REQ_CL, P_CL);
$keptCl2 = $keptCl(SITE_C1, P_CL);
ge_ok('THE STATE #941 IS ABOUT, REACHED BY THE REAL CODE: the first run kept her name at the first organisation and stopped; the second, under the narrower rule, CLEARED that row and took her off the gift, and stopped again - while her account still names her and the request waits at "pending review"',
    $runCl1 instanceof Throwable && $keptCl1 !== null && $keptCl1['fullName'] === 'Clara Cleared' && $keptCl1['clearedAt'] === null
    && $runCl2 instanceof Throwable && $keptCl2 !== null && $keptCl2['clearedAt'] !== null && $keptCl2['fullName'] === null
    && $donorCl($cl['giftFirst']) === null && $donorCl($cl['giftC2']) === P_CL
    && $accountCl(P_CL) === ['fullName' => 'Clara Cleared', 'emailAddress' => 'clara.cleared@selftest.invalid', 'isActive' => 1]
    && $statusCl(REQ_CL) === 'pending_review',
    json_encode(['run 1' => $runCl1 instanceof Throwable ? 'stopped' : $runCl1, 'run 2' => $runCl2 instanceof Throwable ? 'stopped' : $runCl2,
        'row after 1' => $keptCl1, 'row after 2' => $keptCl2, 'account' => $accountCl(P_CL), 'status' => $statusCl(REQ_CL)]));

// She is still a member, and goes on giving: a tax declaration, a gift it
// covers, and a gift from before it (entered late) that it does not.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$cl['declaration'] = ge_declaration(SITE_C1, P_CL, $ago(100), '3 Clara Close', 'CC3 3CC');
$cl['giftCovered'] = ge_gift(SITE_C1, P_CL, $ago(50), 2500, $catC1);
$cl['giftBefore']  = ge_gift(SITE_C1, P_CL, $ago(150), 900, $catC1);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_dropTrigger('selftest_gdpr_stop_c2');

// 🗂️ THE ISSUE'S OWN CASE: the first request is CANCELLED and she files a
//    NEW one (#941 check round 1, after the checker's scenario X3). The cancel
//    page refuses a request whose run has changed anything
//    (GdprEraser::runHasChangedAnything()), so the cancel is written by hand
//    here, as somebody changing the status in the database would; the page's
//    own comment names that as the thing it cannot stop. This matters because
//    the kept row records WHICH request it belongs to, and the clearing of
//    the name is written on that request's trail: if the row went on naming
//    the cancelled request, the clearing would land on a request nobody is
//    looking at - and if that request were ever deleted (`fk_gkd_request` is
//    ON DELETE SET NULL), clearKeptGivingIdentity() would refuse for ever and
//    the name would never be cleared. Running every run under ONE request, as
//    this section first did, could not tell those apart.
ge_q("UPDATE `tblErasureRequest` SET `status` = 'cancelled' WHERE `requestID` = ?", 'i', [REQ_CL]);
ge_request(REQ_CL2, P_CL, 'clara.cleared@selftest.invalid', 'Clara Cleared', 'processing');
ge_q('UPDATE `tblErasureRequest` SET `siteID` = ? WHERE `requestID` = ?', 'ii', [SITE_C1, REQ_CL2]);
$trailLen = static fn (int $requestId): int => (int) (ge_one('SELECT COUNT(*) AS `n` FROM `tblErasureAudit` WHERE `requestID` = ?', 'i', [$requestId])['n'] ?? -1);
$firstRequestLines = $trailLen(REQ_CL);

// What My data and Request erasure tell her NOW, before the run that does it.
$outlookCl = GdprEraser::givingOutlook(P_CL);
$runCl3    = ge_execute(REQ_CL2, P_CL);
$keptCl3   = $keptCl(SITE_C1, P_CL);
$stillHers = static fn (): int => (int) (ge_one('SELECT COUNT(*) AS `n` FROM `tblGivingEntry` WHERE `donorID` = ?', 'i', [P_CL])['n'] ?? -1);
$outlookSays = static fn (string $kind): array => array_intersect_key($outlookCl[$kind], ['keep' => 1, 'loseRule' => 1, 'loseDue' => 1]);
ge_ok('WHAT SHE WAS TOLD BEFOREHAND IS WHAT THE RUN DID: her page counted 2 gifts keeping her name (the covered one here, the one at the organisation that keeps every gift), 1 losing it and 1 declaration kept; afterwards exactly 2 gifts carry her number and her declaration has a live kept name beside it',
    is_array($runCl3) === true && $outlookSays('gifts') === ['keep' => 2, 'loseRule' => 1, 'loseDue' => 0]
    && $outlookSays('declarations') === ['keep' => 1, 'loseRule' => 0, 'loseDue' => 0]
    && $stillHers() === 2 && $keptCl3 !== null && $keptCl3['clearedAt'] === null,
    json_encode(['told' => ['gifts' => $outlookSays('gifts'), 'declarations' => $outlookSays('declarations')],
        'gifts still hers' => $stillHers(), 'row' => $keptCl3]));
ge_ok('THE CLEARED ROW IS WORKED OUT AGAIN AND KEPT AGAIN, as a first run would: her name read from the account before it was emptied, the address from the new declaration, today\'s rule, counted from the covered gift, tied to her NEW request, not the cancelled one; the covered gift keeps her number, the one from before the declaration loses it; and the request is COMPLETED with her account emptied',
    is_array($runCl3) === true && (int) $runCl3['failed'] === 0 && $statusCl(REQ_CL2) === 'completed'
    && $keptCl3 !== null && (int) $keptCl3['keptDonorID'] === (int) $keptCl2['keptDonorID']
    && $keptCl3['fullName'] === 'Clara Cleared' && $keptCl3['address'] === '3 Clara Close' && $keptCl3['postcode'] === 'CC3 3CC'
    && $keptCl3['scope'] === GivingRetention::SCOPE_RECEIPTED && $keptCl3['lastGiftDate'] === $ago(50)
    && (int) $keptCl3['keptGiftCount'] === 1 && (int) $keptCl3['erasureRequestID'] === REQ_CL2
    && $donorCl($cl['giftCovered']) === P_CL && $donorCl($cl['giftBefore']) === null && $donorCl($cl['giftFirst']) === null
    && $accountCl(P_CL)['fullName'] === '[Deleted User]',
    json_encode(['run' => is_array($runCl3) === true ? ['failed' => $runCl3['failed']] : (string) $runCl3, 'status' => $statusCl(REQ_CL2),
        'row' => $keptCl3, 'covered' => $donorCl($cl['giftCovered']), 'before' => $donorCl($cl['giftBefore']), 'account' => $accountCl(P_CL)]));
// The issue's own statement of the fault, asked of the whole database: after a
// completed request, a gift may carry the person's number only where a LIVE
// kept row stands beside it - the one thing that will ever clear it.
$orphanCl = (int) (ge_one(
    'SELECT COUNT(*) AS `n` FROM `tblGivingEntry` `e` WHERE `e`.`donorID` = ? AND NOT EXISTS '
    . '(SELECT 1 FROM `tblGivingKeptDonors` `k` WHERE `k`.`siteID` = `e`.`siteID` AND `k`.`donorID` = `e`.`donorID` AND `k`.`clearedAt` IS NULL)',
    'i',
    [P_CL]
)['n'] ?? -1);
ge_ok('NO GIFT IS LEFT NAMING HER WITH NOTHING TO CLEAR IT: every gift that still carries her number has a live kept row beside it at its organisation (the fault left two)',
    $orphanCl === 0, $orphanCl . ' gift(s) carry her number with no live kept row beside them');
$lineCl = ge_one(
    "SELECT `action`, `details` FROM `tblErasureAudit` WHERE `requestID` = ? AND `tableName` = 'GivingRecords' AND `recordKey` = ?",
    'is',
    [REQ_CL2, 'organisation #' . SITE_C1]
);
// The line says what the row HOLDS, read back after the write - not where it
// came from (#941 check rounds 1 and 2; the "came from" sentence was wrong
// twice). Her row holds her name and her declaration's address.
ge_ok('...and the line on the NEW request\'s trail SAYS what happened - kept again after an earlier run had cleared it, worked out from the start, and that the row holds the name and a home address - and never "Nothing was changed", and never her name or address',
    $lineCl !== null && $lineCl['action'] === 'retain' && str_contains((string) $lineCl['details'], 'later emptied it, while the account still named')
    && str_contains((string) $lineCl['details'], 'worked them out again from the start')
    && str_contains((string) $lineCl['details'], 'Kept on this record: the name and a home address.')
    && str_contains((string) $lineCl['details'], 'Nothing was changed') === false
    && preg_match('/Clara|Clara Close|CC3/', (string) $lineCl['details']) !== 1,
    json_encode($lineCl));

// 🧾 WHEN THE NAME IS FINALLY CLEARED, THE LINE GOES ON THE NEW REQUEST'S
//    TRAIL - the one that really erased her - and nothing is added to the
//    cancelled one. The organisation confirms a one-year figure, and the
//    clearing is asked as of a day long after her keep-until date.
ge_setting(SITE_C1, GivingRetention::KEY_YEARS, '1');
ge_setting(SITE_C1, GivingRetention::KEY_CONFIRMED, 'true');
ge_setting(SITE_C1, GivingRetention::KEY_CONFIRMED_ON, $todayG1);
$firstBeforeClear = $trailLen(REQ_CL);
$clearedCl  = GdprEraser::clearKeptGivingIdentity((int) $keptCl3['keptDonorID'], '2100-01-01');
$clearLine  = ge_one(
    "SELECT `action`, `details` FROM `tblErasureAudit` WHERE `requestID` = ? AND `tableName` = 'GivingRecords' AND `recordKey` = ? AND `action` = 'anonymise'",
    'is',
    [REQ_CL2, 'organisation #' . SITE_C1]
);
ge_ok('...and WHEN HER NAME IS CLEARED, the line goes on her NEW request\'s trail and nothing on the cancelled one: the row is cleared and the covered gift loses her number',
    $clearedCl === 'cleared' && $clearLine !== null && str_contains((string) $clearLine['details'], 'has passed')
    && $trailLen(REQ_CL) === $firstBeforeClear && $firstBeforeClear === $firstRequestLines
    && ($keptCl(SITE_C1, P_CL)['clearedAt'] ?? null) !== null && $donorCl($cl['giftCovered']) === null,
    json_encode(['clearing' => $clearedCl, 'line on the new request' => $clearLine, 'cancelled request lines before/after' => [$firstRequestLines, $firstBeforeClear, $trailLen(REQ_CL)],
        'row' => $keptCl(SITE_C1, P_CL), 'covered gift' => $donorCl($cl['giftCovered'])]));

// ---- Beside an EMPTIED account --------------------------------------------
// The row stays cleared and no name is written: the account names nobody.
// The state is written by hand here, said plainly: a cleared row beside an
// emptied account is what the retention job's clearing leaves (it takes the
// donor off every gift there at that moment), and a gift carrying the number
// afterwards would have to have been recorded against the emptied account
// since. The portal's own gift form matches a donor by an active membership,
// which the erasure deletes, so none is expected - read, not measured. What
// this checks is that a completed request does not depend on that.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_CE, 'Cecil Emptied', 'cecil.emptied@selftest.invalid');
ge_q("UPDATE `tblUsers` SET `fullName` = '[Deleted User]', `emailAddress` = ?, `isActive` = 0 WHERE `userID` = ?", 'si',
    [str_replace('{rid}', (string) REQ_CE, GdprEraser::TOMBSTONE_EMAIL), P_CE]);
ge_q('INSERT INTO `tblGivingKeptDonors` (`siteID`, `donorID`, `erasureRequestID`, `fullName`, `address`, `postcode`, `scope`, `lastGiftDate`, `keptGiftCount`, `createdAt`, `clearedAt`) '
    . "VALUES (?, ?, NULL, NULL, NULL, NULL, 'receipted', ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())", 'iis', [SITE_C1, P_CE, $ago(4000)]);
$ce = ge_gift(SITE_C1, P_CE, $ago(20), 700, $catC1);
// #970 item 3: a tax declaration recorded against the emptied account since,
// still holding a home address - the keep step used to take the donor off the
// gift beside it and leave this address in place.
ge_q("INSERT INTO `tblGiftAidDeclaration` (`siteID`, `donorID`, `address`, `postcode`, `acceptedIP`, `signaturePath`, `notes`, `validFrom`) "
    . "VALUES (?, ?, '9 Since Road', 'ZZ9 7ZZ', '203.0.113.97', '_uploads/giving/signatures/ce-since.png', 'written since', ?)", 'iis',
    [SITE_C1, P_CE, $ago(20)]);
$ceDeclaration = (int) $mysqli->insert_id;
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_CE, P_CE, str_replace('{rid}', (string) REQ_CE, GdprEraser::TOMBSTONE_EMAIL), '[Deleted User]', 'processing');
$runCe  = ge_execute(REQ_CE, P_CE);
$keptCe = $keptCl(SITE_C1, P_CE);
$lineCe = ge_one("SELECT `action`, `details` FROM `tblErasureAudit` WHERE `requestID` = ? AND `tableName` = 'GivingRecords' AND `recordKey` = ?", 'is',
    [REQ_CE, 'organisation #' . SITE_C1]);
$ceDeclarationNow = ge_one('SELECT `donorID`, `address`, `postcode`, `acceptedIP`, `signaturePath`, `notes` FROM `tblGiftAidDeclaration` WHERE `declarationID` = ?', 'i', [$ceDeclaration]);
ge_ok('BESIDE AN EMPTIED ACCOUNT the cleared row STAYS cleared with no name written, a gift still carrying the number loses it, a tax declaration written since loses its address, postcode, network address, signature and notes but keeps the account number (#970), the line says so, and the request completes',
    is_array($runCe) === true && (int) $runCe['failed'] === 0 && $statusCl(REQ_CE) === 'completed'
    && $keptCe !== null && $keptCe['clearedAt'] !== null && $keptCe['fullName'] === null && $keptCe['address'] === null
    && $donorCl($ce) === null && $lineCe !== null && $lineCe['action'] === 'anonymise'
    && str_contains((string) $lineCe['details'], 'recorded against the emptied account since then')
    && $ceDeclarationNow !== null && (int) $ceDeclarationNow['donorID'] === P_CE && $ceDeclarationNow['address'] === null
    && $ceDeclarationNow['postcode'] === null && $ceDeclarationNow['notes'] === null
    && $ceDeclarationNow['acceptedIP'] === null && $ceDeclarationNow['signaturePath'] === null
    && str_contains((string) $lineCe['details'], '1 tax declaration recorded against it since then has had the home address'),
    json_encode(['run' => is_array($runCe) === true ? ['failed' => $runCe['failed']] : (string) $runCe, 'status' => $statusCl(REQ_CE),
        'row' => $keptCe, 'gift' => $donorCl($ce), 'declaration' => $ceDeclarationNow, 'line' => $lineCe]));

// ---- #970 item 1: a gift the person recorded for THEMSELVES ----
// Its `recordedByID` and its `donorID` are both theirs, so it matched the
// "somebody else's gift ... who entered it is detached" instruction too and was
// counted there - reading as losing their number, while the gift row beside it
// may keep it for tax. That count now leaves out their own gifts, which are
// counted (and worded) on their own gift rows. One gift for herself, one for
// somebody else: the "somebody else's gift" row must count exactly ONE, and her
// own gift rows exactly one between them.
ge_user(P_SELF, 'Selma Self', 'selma.self@selftest.invalid');
$giftFields = ['siteID' => SITE_C1, 'donatedAt' => $ago(30), 'amountPence' => 500, 'categoryID' => $catC1, 'method' => 'bank-transfer',
    'donorName' => null, 'pledgeID' => null, 'campaignID' => null, 'currency' => 'GBP'];
$selfGift  = ge_insert('tblGivingEntry', ['donorID' => P_SELF, 'recordedByID' => P_SELF], $giftFields);
$otherGift = ge_insert('tblGivingEntry', ['donorID' => ADMIN, 'recordedByID' => P_SELF], $giftFields);
// #970 check round 2: the same untruth on ANY "acted on it" line whose row is
// also the person's own - a giving statement a treasurer issued to herself,
// and a leadership assignment she made of herself. One of her own and one for
// somebody else, each.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ([P_SELF, ADMIN] as $statementFor) {
    ge_q('INSERT INTO `tblGivingStatementLog` (`siteID`, `donorID`, `periodKey`, `fromDate`, `toDate`, `createdByID`) VALUES (?, ?, ?, ?, ?, ?)', 'iisssi',
        [SITE_C1, $statementFor, '2024-04-06_2025-04-05', '2024-04-06', '2025-04-05', P_SELF]);
    ge_q('INSERT INTO `tblLeadershipAssignments` (`siteID`, `roleID`, `userID`, `createdByID`) VALUES (?, 970, ?, ?)', 'iii', [SITE_C1, $statementFor, P_SELF]);
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$selfRows = ['gift-else' => 0, 'gift-own' => 0, 'statement-else' => 0, 'leadership-else' => 0];
foreach (GdprEraser::inventory(P_SELF) as $held) {
    $somebodyElse = str_starts_with((string) $held['reason'], 'somebody else\'s');
    if ($held['table'] === 'tblGivingEntry') {
        $selfRows[$somebodyElse === true ? 'gift-else' : 'gift-own'] += (int) $held['rows'];
    } elseif ($held['table'] === 'tblGivingStatementLog' && $somebodyElse === true) {
        $selfRows['statement-else'] += (int) $held['rows'];
    } elseif ($held['table'] === 'tblLeadershipAssignments' && $somebodyElse === true) {
        $selfRows['leadership-else'] += (int) $held['rows'];
    }
}
ge_ok('A RECORD THAT IS ALSO HER OWN is counted once, on her own rows, and NOT under "somebody else\'s ...": a gift she recorded for herself, a giving statement she issued to herself, a leadership assignment she made of herself - only the one she made for somebody else is counted there, each (#970)',
    $selfRows === ['gift-else' => 1, 'gift-own' => 1, 'statement-else' => 1, 'leadership-else' => 1],
    json_encode($selfRows));
// ...and the COUNT is all that changed: carrying out her request still takes
// her number off BOTH gifts as the one who recorded them (#970 check round 2:
// a leave-out planted into the erasure's own match left every suite green).
ge_request(REQ_SELF, P_SELF, 'selma.self@selftest.invalid', 'Selma Self', 'processing');
$runSelf = ge_execute(REQ_SELF, P_SELF);
$recordedNow = ge_q('SELECT `recordedByID` FROM `tblGivingEntry` WHERE `entryID` IN (?, ?)', 'ii', [(int) $selfGift['key']['entryID'], (int) $otherGift['key']['entryID']]);
// The STATEMENT is what makes this check able to fail: the giving step takes
// her off her own gift as DONOR before the walk reaches "who entered it", so by
// then that gift no longer looks like hers and a leave-out planted into the
// erasure's own match would still empty it. A statement keeps its donorID
// (the database does not allow it to be empty), so a planted leave-out keeps
// "who issued it" on the one she issued to herself - and this goes red.
$issuedNow = ge_q('SELECT `createdByID` FROM `tblGivingStatementLog` WHERE `siteID` = ? AND `donorID` IN (?, ?) AND `periodKey` = ?', 'iiis',
    [SITE_C1, P_SELF, ADMIN, '2024-04-06_2025-04-05']);
ge_ok('...AND HER ERASURE STILL EMPTIES "who entered it" and "who issued it" on her OWN gift and statement as well as on those for somebody else - only the count leaves her own out (#970)',
    is_array($runSelf) === true && count($recordedNow) === 2 && array_column($recordedNow, 'recordedByID') === [null, null]
    && count($issuedNow) === 2 && array_column($issuedNow, 'createdByID') === [null, null],
    json_encode(['run' => is_array($runSelf) === true ? ['failed' => $runSelf['failed']] : (string) $runSelf, 'gifts' => $recordedNow, 'statements' => $issuedNow]));

// ---- What the line says when NO home address is kept (#941 check round 2) ----
// The kept-record line used to say where the address CAME FROM, and was wrong
// in two of these three: "the home address from the account" over an account
// address of '' (written whenever a member saves their directory entry with
// the box blank), and "none is held" when one IS held - at another
// organisation. It now reads the row back. Each donor gives at the second
// organisation, which keeps every gift, so a row is written there.
$noAddress = static function (int $person, int $requestId, string $email, ?string $accountAddress, bool $declarationElsewhere) use ($ago, $catC2, $keptCl, $mysqli): array {
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
    ge_user($person, 'No Address ' . $person, $email);
    ge_q('UPDATE `tblUsers` SET `displayAddress` = ? WHERE `userID` = ?', 'si', [$accountAddress, $person]);
    if ($declarationElsewhere === true) {
        ge_declaration(SITE_C1, $person, $ago(100), '9 Other Org Road', 'OO9 9OO');
    }
    ge_gift(SITE_C2, $person, $ago(30), 1200, $catC2);
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
    ge_request($requestId, $person, $email, 'No Address ' . $person, 'processing');
    $run  = ge_execute($requestId, $person);
    $row  = $keptCl(SITE_C2, $person);
    $line = ge_one("SELECT `details` FROM `tblErasureAudit` WHERE `requestID` = ? AND `tableName` = 'GivingRecords' AND `recordKey` = ?", 'is',
        [$requestId, 'organisation #' . SITE_C2]);

    return ['run' => is_array($run) === true ? (int) $run['failed'] : 'stopped', 'address' => $row === null ? 'no row' : $row['address'],
        'postcode' => $row === null ? 'no row' : $row['postcode'], 'line' => (string) ($line['details'] ?? ''),
        'elsewhere' => $declarationElsewhere === true ? ($keptCl(SITE_C1, $person)['address'] ?? 'no row') : null];
};
$saysNone = static fn (array $r): bool => $r['run'] === 0 && $r['address'] === null && $r['postcode'] === null
    && str_contains($r['line'], 'Kept on this record: the name and no home address.')
    && str_contains($r['line'], 'a home address') === false && str_contains($r['line'], 'from the account') === false;
$naEmpty = $noAddress(P_NA_EMPTY, REQ_NA_EMPTY, 'na.empty@selftest.invalid', '', false);
ge_ok('AN ACCOUNT ADDRESS OF \'\' IS NO ADDRESS: the kept row holds NULL, not an empty "address", and the line says no home address was kept',
    $saysNone($naEmpty) === true, json_encode($naEmpty));
$naNull = $noAddress(P_NA_NULL, REQ_NA_NULL, 'na.null@selftest.invalid', null, false);
ge_ok('AN ACCOUNT WITH NO ADDRESS: the kept row holds NULL and the line says no home address was kept',
    $saysNone($naNull) === true, json_encode($naNull));
$naOther = $noAddress(P_NA_OTHER, REQ_NA_OTHER, 'na.other@selftest.invalid', null, true);
ge_ok('AN ADDRESS HELD ONLY AT ANOTHER ORGANISATION is not borrowed: this organisation\'s row holds NULL and its line says no home address was kept, while the other organisation keeps its own declaration\'s address',
    $saysNone($naOther) === true && $naOther['elsewhere'] === '9 Other Org Road', json_encode($naOther));

// ---- #941 check round 3: what is STORED, what the line SAYS, and the claim file ----
// A third organisation that keeps every gift, so a row is written for each of
// these donors with or without a tax declaration. Its keep-until figure is not
// confirmed, so nothing here is cleared. Each donor is chosen to make ONE
// branch matter, and each check names the branch it pins:
//   A  a real ACCOUNT address and no declaration   -> the row keeps it, the line says so
//   B  an account address of white space only       -> stored NULL
//   C  a declaration whose postcode is ''           -> postcode stored NULL, address kept
//   D/E/F  an account name of '', NULL, white space -> name stored NULL
//   G  an account ALREADY emptied before the run    -> no name kept
//   H  a kept row an OLDER version wrote with ''    -> read as nothing
//   I  an earlier run's row emptied by step 4       -> the line says what it held
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_C3, 'timezone' => 'Europe/London']);
$catC3 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_C3]));
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_setting(SITE_C3, GivingRetention::KEY_SCOPE, GivingRetention::SCOPE_ALL);
$kept4 = static fn (int $person): ?array => ge_one('SELECT `fullName`, `address`, `postcode` FROM `tblGivingKeptDonors` WHERE `siteID` = ? AND `donorID` = ?', 'ii', [SITE_C3, $person]);
$line4 = static fn (int $requestId, int $siteId): string => (string) (ge_one(
    "SELECT `details` FROM `tblErasureAudit` WHERE `requestID` = ? AND `tableName` = 'GivingRecords' AND `recordKey` = ? ORDER BY `auditID` DESC LIMIT 1",
    'is',
    [$requestId, 'organisation #' . $siteId]
)['details'] ?? '');
/**
 * One donor at the third organisation: the account as given, an optional
 * declaration, one gift of `$pence` (a declared gift is in the claim file),
 * then the real erasure. `$emptied` empties the account first, as an earlier
 * erasure that never reached the giving step would have.
 */
$case4 = static function (int $person, int $requestId, ?string $name, ?string $accountAddress, ?array $declaration, int $pence, bool $emptied = false) use ($ago, $catC3, $mysqli): mixed {
    $email = 'case' . $person . '@selftest.invalid';
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
    ge_user($person, 'Placeholder', $email);
    ge_q('UPDATE `tblUsers` SET `fullName` = ?, `displayAddress` = ? WHERE `userID` = ?', 'ssi', [$name, $accountAddress, $person]);
    if ($emptied === true) {
        ge_q("UPDATE `tblUsers` SET `fullName` = ?, `emailAddress` = ?, `isActive` = 0 WHERE `userID` = ?", 'ssi',
            [GdprEraser::TOMBSTONE_NAME, str_replace('{rid}', (string) $requestId, GdprEraser::TOMBSTONE_EMAIL), $person]);
    }
    if ($declaration !== null) {
        $declRef = ge_declaration(SITE_C3, $person, $ago(400), $declaration[0], 'PLACEHOLDER');
        ge_q('UPDATE `tblGiftAidDeclaration` SET `postcode` = ? WHERE `declarationID` = ?', 'si', [$declaration[1], ge_id($declRef)]);
    }
    ge_gift(SITE_C3, $person, $ago(60), $pence, $catC3);
    $mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
    ge_request($requestId, $person, $email, 'Case ' . $person, 'processing');

    return ge_execute($requestId, $person);
};
$ranOk = static fn (mixed $run): bool => is_array($run) === true && (int) $run['failed'] === 0;

// A: the headline property - a home address kept from the ACCOUNT, with no
// declaration anywhere. Every earlier "a home address" case had a
// declaration, so a line that only asked "was there a declaration?" passed.
$runA = $case4(P_K_A, REQ_K_A, 'Ann Account', '4 Account Road', null, 1001);
ge_ok('A HOME ADDRESS KEPT FROM THE ACCOUNT, with no declaration at all: the row holds it and the line says a home address was kept',
    $ranOk($runA) && ($kept4(P_K_A)['address'] ?? null) === '4 Account Road'
    && str_contains($line4(REQ_K_A, SITE_C3), 'Kept on this record: the name and a home address.'),
    json_encode(['row' => $kept4(P_K_A), 'line' => $line4(REQ_K_A, SITE_C3)]));
// B: white space is blank.
$runB = $case4(P_K_B, REQ_K_B, 'Ben Spaces', "  \t ", null, 1002);
ge_ok('AN ACCOUNT ADDRESS OF ONLY WHITE SPACE IS NO ADDRESS: stored as NULL, and the line says no home address',
    $ranOk($runB) && $kept4(P_K_B) !== null && $kept4(P_K_B)['address'] === null
    && str_contains($line4(REQ_K_B, SITE_C3), 'Kept on this record: the name and no home address.'),
    json_encode(['row' => $kept4(P_K_B), 'line' => $line4(REQ_K_B, SITE_C3)]));
// C: a declaration's blank postcode is stored as NULL; its address is kept.
$runC = $case4(P_K_C, REQ_K_C, 'Cy Declared', null, ['5 Declaration Road', ''], 1003);
ge_ok('A DECLARATION WHOSE POSTCODE IS \'\': the address is kept and the postcode is stored as NULL, not an empty value',
    $ranOk($runC) && $kept4(P_K_C) !== null && $kept4(P_K_C)['address'] === '5 Declaration Road' && $kept4(P_K_C)['postcode'] === null,
    json_encode($kept4(P_K_C)));
// D, E, F: a blank, missing or white-space account name. Each has a
// declaration, so its gift is in the claim file below.
$runD = $case4(P_K_D, REQ_K_D, '', null, ['6 Dee Road', 'DD6 6DD'], 1104);
$runE = $case4(P_K_E, REQ_K_E, null, null, ['7 Eee Road', 'EE7 7EE'], 1105);
$runF = $case4(P_K_F, REQ_K_F, "  \t", null, ['8 Eff Road', 'FF8 8FF'], 1106);
ge_ok('AN ACCOUNT NAME OF \'\', NULL OR WHITE SPACE IS NO NAME: each kept row stores NULL, and each line says no name was kept',
    $ranOk($runD) && $ranOk($runE) && $ranOk($runF)
    && $kept4(P_K_D) !== null && $kept4(P_K_D)['fullName'] === null && $kept4(P_K_E) !== null && $kept4(P_K_E)['fullName'] === null
    && $kept4(P_K_F) !== null && $kept4(P_K_F)['fullName'] === null
    && str_contains($line4(REQ_K_D, SITE_C3), 'Kept on this record: no name and a home address.')
    && str_contains($line4(REQ_K_E, SITE_C3), 'Kept on this record: no name and a home address.')
    && str_contains($line4(REQ_K_F, SITE_C3), 'Kept on this record: no name and a home address.'),
    json_encode(['D' => $kept4(P_K_D), 'E' => $kept4(P_K_E), 'F' => $kept4(P_K_F)]));
// G: an account already emptied before the run reached the giving step.
$runG = $case4(P_K_G, REQ_K_G, 'Gil Gone', null, ['9 Gee Road', 'GG9 9GG'], 1107, true);
// 🧾 THE TAX CLAIM FILE. It read the name as COALESCE(kept name, account
//    name), so a kept row with no name fell through to the emptied account's
//    "[Deleted User]" (measured: the row read "[Deleted,User]"). A nameless
//    donor's row is written with an empty first and last name, as it always
//    was for a nameless donor - HMRC's upload refuses that, so somebody looks.
$claimRowsK = [];
foreach (array_filter(explode("\n", Giving::buildHmrcCsv(SITE_C3, $ago(400), $todayG1))) as $csvLine) {
    $cells = str_getcsv($csvLine, ',', '"', '');
    $claimRowsK[(string) ($cells[8] ?? '')] = $cells;
}
$claimText = Giving::buildHmrcCsv(SITE_C3, $ago(400), $todayG1);
$nameCells = static fn (string $amount): ?array => isset($claimRowsK[$amount]) === true ? [$claimRowsK[$amount][1], $claimRowsK[$amount][2]] : null;
ge_ok('THE CLAIM FILE NEVER CARRIES THE MADE-UP NAME for a just-erased donor whose name was \'\', NULL or white space: each row has an empty first and last name, as a nameless donor always had, and their house and postcode; a named donor\'s row keeps the name',
    $ranOk($runD) && str_contains($claimText, 'Deleted') === false && str_contains($claimText, GdprEraser::TOMBSTONE_NAME) === false
    && $nameCells('11.04') === ['', ''] && $nameCells('11.05') === ['', ''] && $nameCells('11.06') === ['', '']
    && ($claimRowsK['11.04'][3] ?? '') === '6 Dee Road' && ($claimRowsK['11.04'][4] ?? '') === 'DD6 6DD'
    && $nameCells('10.03') === ['Cy', 'Declared'],
    $claimText);
ge_ok('...and for a donor whose account was ALREADY EMPTIED before the run (no name could be kept): an empty name, never "[Deleted User]"',
    $ranOk($runG) && $kept4(P_K_G) !== null && $kept4(P_K_G)['fullName'] === null && $nameCells('11.07') === ['', '']
    && str_contains($line4(REQ_K_G, SITE_C3), 'Kept on this record: no name and a home address.'),
    json_encode(['row' => $kept4(P_K_G), 'claim row' => $claimRowsK['11.07'] ?? null, 'line' => $line4(REQ_K_G, SITE_C3)]));
// (#941 round 6, answering check round 5: an erased account switched back ON
// is now one row of the table at the end of this section; the single case
// that stood here, added in round 5, left this donor switched on afterwards.)

// H: a row an OLDER version wrote, holding '' rather than NULL, beside an
// emptied account. Written by hand, said plainly: no version of the code in
// this repository today writes ''. The later run leaves what the earlier run
// kept exactly as it is, and the line must read the '' as nothing.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_K_H, 'Placeholder', 'case.h@selftest.invalid');
ge_q("UPDATE `tblUsers` SET `fullName` = ?, `emailAddress` = ?, `isActive` = 0 WHERE `userID` = ?", 'ssi',
    [GdprEraser::TOMBSTONE_NAME, str_replace('{rid}', (string) REQ_K_H, GdprEraser::TOMBSTONE_EMAIL), P_K_H]);
ge_q("INSERT INTO `tblGivingKeptDonors` (`siteID`, `donorID`, `erasureRequestID`, `fullName`, `address`, `postcode`, `scope`, `lastGiftDate`, `keptGiftCount`, `createdAt`) "
    . "VALUES (?, ?, NULL, '', '', '', 'all', ?, 1, UTC_TIMESTAMP())", 'iis', [SITE_C3, P_K_H, $ago(90)]);
ge_gift(SITE_C3, P_K_H, $ago(90), 1201, $catC3);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_K_H, P_K_H, str_replace('{rid}', (string) REQ_K_H, GdprEraser::TOMBSTONE_EMAIL), 'Case H', 'processing');
$runH = ge_execute(REQ_K_H, P_K_H);
ge_ok('A ROW AN OLDER VERSION WROTE WITH \'\' IS READ AS NOTHING: the later run leaves it exactly as it was, and the line says no name and no home address',
    $ranOk($runH) && $kept4(P_K_H) === ['fullName' => '', 'address' => '', 'postcode' => '']
    && str_contains($line4(REQ_K_H, SITE_C3), 'Kept on this record: no name and no home address.'),
    json_encode(['row' => $kept4(P_K_H), 'line' => $line4(REQ_K_H, SITE_C3)]));

// I: step 4 empties an earlier run's row beside a LIVE account, because
// nothing needs it any more (her gift there is not covered and the first
// organisation keeps only "tax gifts"). The earlier row holds a name and NO
// address; the line used to say "a name and address" whatever it held. The
// earlier row is written by hand, as section 14's are: the state is what a
// run that stopped before emptying the account leaves.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_user(P_K_I, 'Ivy Earlier', 'case.i@selftest.invalid');
ge_q('INSERT INTO `tblGivingKeptDonors` (`siteID`, `donorID`, `erasureRequestID`, `fullName`, `address`, `postcode`, `scope`, `lastGiftDate`, `keptGiftCount`, `createdAt`) '
    . "VALUES (?, ?, ?, 'Ivy Earlier', NULL, NULL, 'receipted', ?, 1, UTC_TIMESTAMP())", 'iiis', [SITE_C1, P_K_I, REQ_K_I, $ago(70)]);
ge_gift(SITE_C1, P_K_I, $ago(70), 1301, $catC1);
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
ge_request(REQ_K_I, P_K_I, 'case.i@selftest.invalid', 'Ivy Earlier', 'processing');
$runI  = ge_execute(REQ_K_I, P_K_I);
$keptI = ge_one('SELECT `fullName`, `clearedAt` FROM `tblGivingKeptDonors` WHERE `siteID` = ? AND `donorID` = ?', 'ii', [SITE_C1, P_K_I]);
ge_ok('WHEN AN EARLIER RUN\'S RECORD IS EMPTIED, THE LINE SAYS WHAT IT HELD - read before emptying: the name and no home address - and never "a name and address"',
    $ranOk($runI) && $keptI !== null && $keptI['clearedAt'] !== null && $keptI['fullName'] === null
    && str_contains($line4(REQ_K_I, SITE_C1), 'The record an earlier run kept here held the name and no home address; nothing needs it any more, so it was emptied.')
    && str_contains($line4(REQ_K_I, SITE_C1), 'name and address') === false,
    json_encode(['row' => $keptI, 'line' => $line4(REQ_K_I, SITE_C1)]));

// J: a declaration whose address is only a tab. It passed `address <> ''`, was
// chosen, then stored as NULL - so the account's own address was never tried,
// while the declaration's postcode was kept beside nothing. Such an address
// is no address: the account's is kept, and no postcode from a declaration
// that gave none.
$runJ = $case4(P_K_J, REQ_K_J, 'Jay Tab', '10 Jay Road', ["\t", 'JJ1 1JJ'], 1008);
ge_ok('A DECLARATION ADDRESS OF ONLY A TAB IS NO ADDRESS: the account\'s address is kept instead, and the postcode of that empty declaration is not',
    $ranOk($runJ) && $kept4(P_K_J) !== null && $kept4(P_K_J)['address'] === '10 Jay Road' && $kept4(P_K_J)['postcode'] === null,
    json_encode($kept4(P_K_J)));

// =============================================================================
// 🧮 THE CLAIM FILE'S NAME RULE, OVER THE WHOLE TABLE (#941 rounds 6 and 7)
// =============================================================================
// Rounds 4 and 5 added cases (round 4 two, round 5 one), and each pinned the rule
// from one side only: a branch keyed on `isActive` one way passed every check,
// then a branch keyed on it the OTHER way passed the next. So round 6 (answering
// check round 5) stopped testing the rule by examples and built one donor per
// combination. Round 7 (answering check round 6) widened two dimensions the
// first table had collapsed: a CLEARED kept row was always nameless, so code
// that joined cleared rows changed nothing the table could see; and the made-up
// name appeared only in its own capitals, so a case-sensitive comparison passed.
//
// The facts this check varies (the declaration and the gift differ between donors
// only in the house number and the amount, which identify each row and do not
// touch the name). Each is varied independently:
//
//   the kept row     none; live and named, nameless (NULL) or blank (''); or
//                    cleared and named or nameless (6)
//   the account      switched on, or off (2)
//   the account name the made-up "[Deleted User]", the same in other capitals
//                    ("[deleted user]"), a real name, '', NULL, or white space (6)
//   the e-mail       the made-up one an erasure writes, or a real one (2)
//
// 6 x 2 x 6 x 2 = 144 donors. Many combinations no portal page produces (an
// erased account switched back on; an erased account whose e-mail was changed,
// #977; a kept row beside a live member; a cleared kept row that still holds a
// name). They are built in SQL anyway, because the rule must hold for every
// row the query can see, not only for the rows today's pages write.
//
// THE RULE, worked out here and not read from the code under test:
//   - the kept row JOINS only when it is live (not cleared) AND the account is
//     emptied: switched off, named "[Deleted User]", with the made-up e-mail
//     (GdprEraser::emptiedAccountSql(), which buildHmrcCsv()'s join asks);
//   - "named [Deleted User]" ignores CAPITALS, in the join and in the name rule
//     alike: `tblUsers.fullName` is `utf8mb4_general_ci`, so the database's own
//     `=` does. That is the safe direction - "[deleted user]" is treated as the
//     made-up name and gives an EMPTY name, which HMRC refuses, so a person
//     looks - and a case-SENSITIVE comparison would put the made-up name into
//     the file in other capitals;
//   - when it joins, the kept row's name and nothing else;
//   - otherwise the account's name - except that "[Deleted User]" is never
//     used, and gives an empty name;
//   - a name that is empty, NULL or only white space is an empty name.
// And whatever the combination, "Deleted" appears nowhere in the file.
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
ge_insert('tblSites', [], ['siteID' => SITE_C4, 'timezone' => 'Europe/London']);
$catC4 = ge_id(ge_insert('tblGivingCategory', [], ['siteID' => SITE_C4]));
$tableCases = [];
$n          = 0;
foreach (['none', 'named', 'nameless', 'blank', 'cleared-named', 'cleared-nameless'] as $keptState) {
    foreach ([0, 1] as $active) {
        foreach (['tombstone' => GdprEraser::TOMBSTONE_NAME, 'tombstone-capitals' => strtolower(GdprEraser::TOMBSTONE_NAME),
            'real' => 'Rhea Real', 'empty' => '', 'null' => null, 'spaces' => "  \t "] as $nameKind => $accountName) {
            foreach (['made-up', 'real'] as $emailKind) {
                $person = P_TABLE_FIRST + $n;
                $email  = $emailKind === 'made-up'
                    ? str_replace('{rid}', (string) (990000 + $n), GdprEraser::TOMBSTONE_EMAIL)
                    : 'table' . $n . '@selftest.invalid';
                ge_user($person, 'Placeholder', 'table-placeholder' . $n . '@selftest.invalid');
                ge_q('UPDATE `tblUsers` SET `fullName` = ?, `emailAddress` = ?, `isActive` = ? WHERE `userID` = ?', 'ssii',
                    [$accountName, $email, $active, $person]);
                $declRef = ge_declaration(SITE_C4, $person, $ago(400), ($n + 1) . ' Table Road', 'TT1 1TT');
                $pence   = 30000 + $n;   // a different amount for every donor: how its row is found in the file
                ge_gift(SITE_C4, $person, $ago(30), $pence, $catC4);
                if ($keptState !== 'none') {
                    // A cleared row normally has its name emptied by the clearing;
                    // one that still holds a name is built on purpose, so that code
                    // joining CLEARED rows would show (round 7).
                    $keptName = match ($keptState) {
                        'named', 'cleared-named' => 'Kept Kirby',
                        'blank'                  => '',
                        default                  => null,
                    };
                    $cleared = str_starts_with($keptState, 'cleared-');
                    ge_q('INSERT INTO `tblGivingKeptDonors` (`siteID`, `donorID`, `fullName`, `scope`, `lastGiftDate`, `keptGiftCount`, `createdAt`, `clearedAt`) '
                        . 'VALUES (?, ?, ?, \'all\', ?, 1, UTC_TIMESTAMP(), ' . ($cleared === true ? 'UTC_TIMESTAMP()' : 'NULL') . ')',
                        'iiss', [SITE_C4, $person, $keptName, $ago(30)]);
                }
                $joins    = in_array($keptState, ['named', 'nameless', 'blank'], true) && $active === 0
                    && in_array($nameKind, ['tombstone', 'tombstone-capitals'], true) && $emailKind === 'made-up';
                $expected = $joins === true
                    ? ($keptState === 'named' ? 'Kept Kirby' : '')
                    : ($nameKind === 'real' ? 'Rhea Real' : '');
                $tableCases[number_format($pence / 100, 2, '.', '')] = [
                    'facts' => $keptState . ' kept row, ' . ($active === 1 ? 'on' : 'off') . ', name ' . $nameKind . ', e-mail ' . $emailKind,
                    'joins' => $joins, 'expected' => $expected,
                ];
                $n++;
            }
        }
    }
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$tableFile = Giving::buildHmrcCsv(SITE_C4, $ago(400), $todayG1);
$tableRows = [];
foreach (array_filter(explode("\n", $tableFile)) as $csvLine) {
    $cells = str_getcsv($csvLine, ',', '"', '');
    $tableRows[(string) ($cells[8] ?? '')] = $cells;
}
// The file splits a name into first and last at the first space, after
// trimming: the same is done to the expected name, so a row is compared as the
// two cells HMRC receives.
$asCells = static function (string $name): array {
    $parts = explode(' ', trim($name), 2);

    return [$parts[0] ?? '', $parts[1] ?? ''];
};
$tableWrong = [];
foreach ($tableCases as $amount => $case) {
    $got = isset($tableRows[$amount]) === true ? [$tableRows[$amount][1], $tableRows[$amount][2]] : null;
    if ($got !== $asCells($case['expected'])) {
        $tableWrong[] = $case['facts'] . ': expected ' . json_encode($asCells($case['expected'])) . ', got ' . json_encode($got);
    }
}
$joinedCount = count(array_filter($tableCases, static fn (array $c): bool => $c['joins'] === true));
ge_ok('THE CLAIM FILE\'S NAME, FOR EVERY COMBINATION (' . count($tableCases) . ' donors: kept row - live or cleared, named or not - x switched on/off x account name, the made-up one in any capitals included x e-mail): each row carries exactly the expected name - the kept name when a kept row joins, the real name for a donor with one, and an empty name otherwise - and "Deleted" appears nowhere in the file, in any capitals',
    count($tableCases) === 144 && $joinedCount === 6 && count($tableRows) === 145 && $tableWrong === []
    && stripos($tableFile, 'Deleted') === false,
    count($tableWrong) . ' wrong (of ' . count($tableCases) . ', ' . $joinedCount . ' joining; ' . (count($tableRows) - 1) . ' rows in the file): '
    . implode(' | ', array_slice($tableWrong, 0, 8)));

// =============================================================================
ge_section('24', 'The scrambled network address on the person\'s own asset changes and label scans is emptied, at every organisation, and nobody else\'s is (#938, #1065; D-164, D-178)');
// =============================================================================
// 🧠 WHY THIS SECTION EXISTS. `tblAssetAudit.ipHash`, and `tblAssetScanLog`'s
//    `ipHash` and `userAgentHash`, are salted with this installation's key, so
//    the installation can match them against an address or a browser it is
//    given. Until #938 and #1065 an erasure emptied the account number and left
//    them. The only account column on either table is `actorUserID`, an "acted
//    on it" column, so the hand-written instruction carries them through
//    GdprEraser::ACTOR_OWN_REQUEST_COLUMNS rather than as ordinary free text.
//
//    The world below is real-shaped: the person's own rows at TWO
//    organisations, somebody else's rows at both, and a public scan made
//    without signing in. The fourth kind matters most for the scan log: it has
//    no account number, so nothing may reach it, and it goes on its timer.
ge_user(P_ASSET, 'Asha Asset', 'asha.asset@selftest.invalid');
ge_user(P_ASSET_2, 'Ben Bench', 'ben.bench@selftest.invalid');
$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
$assetAt = [];
foreach ([1, SITE_2] as $assetSite) {
    $assetAt[$assetSite] = (int) array_values(ge_insert('tblAssets', [], ['siteID' => $assetSite, 'isDeleted' => 0])['key'])[0];
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');
$hashOf = static fn (string $what): string => hash('sha256', 'p1019|' . $what);

/** One asset change, with a scrambled address; returns its number. */
$assetChange = static function (int $siteId, int $assetId, ?int $actor, string $ip) use ($mysqli, $hashOf): int {
    $hash  = $hashOf($ip);
    $type  = $actor === null ? 'public' : 'user';
    $stmt  = $mysqli->prepare(
        'INSERT INTO `tblAssetAudit` (`siteID`, `assetID`, `entityType`, `entityID`, `action`, `actorType`, `actorUserID`, `ipHash`) '
        . 'VALUES (?, ?, \'asset\', ?, \'update\', ?, ?, ?)'
    );
    $stmt->bind_param('iiisis', $siteId, $assetId, $assetId, $type, $actor, $hash);
    $stmt->execute();
    $id = (int) $mysqli->insert_id;
    $stmt->close();

    return $id;
};
/** One label scan, with a scrambled address and browser; returns its number. */
$assetScan = static function (int $siteId, int $assetId, ?int $actor, string $ip) use ($mysqli, $hashOf): int {
    $hash    = $hashOf($ip);
    $browser = $hashOf('browser of ' . $ip);
    $context = $actor === null ? 'public' : 'internal';
    $stmt    = $mysqli->prepare(
        'INSERT INTO `tblAssetScanLog` (`siteID`, `assetID`, `scanContext`, `actorUserID`, `ipHash`, `userAgentHash`) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param('iisiss', $siteId, $assetId, $context, $actor, $hash, $browser);
    $stmt->execute();
    $id = (int) $mysqli->insert_id;
    $stmt->close();

    return $id;
};

$ashaChanges = [];
$ashaScans   = [];
$benChanges  = [];
$benScans    = [];
foreach ($assetAt as $assetSite => $assetId) {
    $ashaChanges[] = $assetChange($assetSite, $assetId, P_ASSET, '198.51.100.' . $assetSite);
    $ashaScans[]   = $assetScan($assetSite, $assetId, P_ASSET, '198.51.100.' . $assetSite);
    $benChanges[]  = $assetChange($assetSite, $assetId, P_ASSET_2, '203.0.113.' . $assetSite);
    $benScans[]    = $assetScan($assetSite, $assetId, P_ASSET_2, '203.0.113.' . $assetSite);
}
$publicScan   = $assetScan(1, $assetAt[1], null, '192.0.2.9');
$publicChange = $assetChange(1, $assetAt[1], null, '192.0.2.9');

$readChange = static fn (int $id): ?array => ge_one('SELECT `siteID`, `actorUserID`, `ipHash` FROM `tblAssetAudit` WHERE `auditID` = ?', 'i', [$id]);
$readScan   = static fn (int $id): ?array => ge_one('SELECT `siteID`, `actorUserID`, `ipHash`, `userAgentHash` FROM `tblAssetScanLog` WHERE `scanID` = ?', 'i', [$id]);
$before = [
    'benChanges' => array_map($readChange, $benChanges), 'benScans' => array_map($readScan, $benScans),
    'publicScan' => $readScan($publicScan), 'publicChange' => $readChange($publicChange),
];
$ashaBefore = array_merge(array_map($readChange, $ashaChanges), array_map($readScan, $ashaScans));

ge_request(REQ_ASSET, P_ASSET, 'asha.asset@selftest.invalid', 'Asha Asset', 'processing');
$resultAsset = ge_execute(REQ_ASSET, P_ASSET);

$ashaChangesNow = array_map($readChange, $ashaChanges);
$ashaScansNow   = array_map($readScan, $ashaScans);

ge_ok('the premise: before the run, every one of the person\'s rows at both organisations held a scrambled address (and each scan a scrambled browser), so the checks below can fail',
    count($ashaBefore) === 4
    && array_filter($ashaBefore, static fn (?array $r): bool => is_array($r) === false || $r['ipHash'] === null || (int) $r['actorUserID'] !== P_ASSET) === []
    && array_filter(array_slice($ashaBefore, 2), static fn (?array $r): bool => $r['userAgentHash'] === null) === [],
    json_encode($ashaBefore));

ge_ok('THE PERSON\'S OWN ASSET CHANGES, AT BOTH ORGANISATIONS, LOSE THE SCRAMBLED ADDRESS as well as the account number; the change itself stays (#938, D-164)',
    is_array($resultAsset) === true && $resultAsset['failed'] === 0
    && count($ashaChangesNow) === 2
    && array_filter($ashaChangesNow, static fn (?array $r): bool => is_array($r) === false || $r['ipHash'] !== null || $r['actorUserID'] !== null) === []
    && array_map('intval', array_column($ashaChangesNow, 'siteID')) === [1, SITE_2],
    json_encode(['the run' => is_array($resultAsset) === true ? ['failed' => $resultAsset['failed']] : (string) $resultAsset, 'rows' => $ashaChangesNow]));

ge_ok('THE PERSON\'S OWN LABEL SCANS, AT BOTH ORGANISATIONS, LOSE THE SCRAMBLED ADDRESS AND BROWSER; the scan itself stays, so the count of scans is unchanged (#1065, D-178)',
    count($ashaScansNow) === 2
    && array_filter($ashaScansNow, static fn (?array $r): bool => is_array($r) === false || $r['ipHash'] !== null
        || $r['userAgentHash'] !== null || $r['actorUserID'] !== null) === []
    && array_map('intval', array_column($ashaScansNow, 'siteID')) === [1, SITE_2],
    json_encode($ashaScansNow));

ge_ok('SOMEBODY ELSE\'S ASSET CHANGES AND SCANS ARE UNTOUCHED, at both organisations: their account number, scrambled address and browser are exactly as they were',
    array_map($readChange, $benChanges) === $before['benChanges'] && array_map($readScan, $benScans) === $before['benScans']
    && array_filter($before['benScans'], static fn (?array $r): bool => is_array($r) === false || $r['ipHash'] === null || $r['userAgentHash'] === null) === [],
    json_encode(['before' => $before['benScans'], 'now' => array_map($readScan, $benScans)]));

ge_ok('A SCAN AND A CHANGE MADE WITHOUT SIGNING IN ARE NOT REACHED: they carry no account number, so nothing says whose they are; the scan goes with the rest of the log on its timer',
    $readScan($publicScan) === $before['publicScan'] && $readChange($publicChange) === $before['publicChange']
    && is_array($before['publicScan']) === true && $before['publicScan']['ipHash'] !== null,
    json_encode(['scan' => $readScan($publicScan), 'change' => $readChange($publicChange)]));

// =============================================================================
ge_section('25', 'An erasure deletes the remembered map positions of the addresses held for the person, and stops rather than finishing without doing it (#1067; D-209)');
// =============================================================================
// 🧠 WHY THIS SECTION EXISTS. `tblGeocodeCache` keeps the position an address
//    look-up found, and for a HOME that position is the house (D-183). A row
//    says nothing about whose it is, so the erasure finds them by REBUILDING the
//    keys of every address the portal holds for the person and deleting those
//    (`GdprEraser::eraseRememberedMapPositions()`), as a step that runs BEFORE
//    the table walk empties the addresses it needs.
//
//    Rows are seeded through Geocoder's own private key methods (reflection,
//    the precedent of the geocoder and time-zone tests), never by a hash worked
//    out in this file (#647), and from the spelling the BROWSER sends: the
//    directory's address box has `\n` line breaks in the look-up request while
//    the stored copy has `\r\n`, which is the fault the key's spacing fold
//    exists for. Without the fold the directory row would survive.
//
//    THREE KINDS OF CHECK are here and each is needed: the rows that must go,
//    the rows that must stay (somebody else's, a public venue's, a place the
//    person only TYPED IN, and the stated limit of a country code the portal
//    does not list), and what happens when the step cannot do its work (it
//    STOPS the run rather than failing one step, because a failed step lets the
//    walk empty the addresses and the next run would close the request as
//    completed with the positions still there).
$geoRef  = new ReflectionClass(\Portal\Core\Geocoder::class);
$geoText = $geoRef->getMethod('forwardKeyText');
$geoPub  = $geoRef->getMethod('cacheKey');
$geoHome = $geoRef->getMethod('homeCacheKey');
/** The key a look-up of this address, limited to this country, as this kind, is filed under. */
$geoKey = static function (string $address, ?string $country, string $kind) use ($geoText, $geoPub, $geoHome): ?string {
    $text = $geoText->invoke(null, trim($address), $country);

    return $kind === 'public' ? $geoPub->invoke(null, 'forward', $text) : $geoHome->invoke(null, $text);
};
$geoKeyFile = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . 'enc.key';
if (is_dir(dirname($geoKeyFile)) === false) {
    mkdir(dirname($geoKeyFile), 0700, true);
}
file_put_contents($geoKeyFile, 'selftest-installation-key-for-1067');
/** One remembered answer, filed under the key a look-up would use. */
$geoSeed = static function (string $address, ?string $country, string $kind) use ($geoKey): string {
    $key = $geoKey($address, $country, $kind);
    if ($key === null) {
        throw new RuntimeException('the self-test could not make a home key: its key file is missing');
    }
    ge_q("INSERT INTO `tblGeocodeCache` (`queryHash`, `direction`, `latitude`, `longitude`, `provider`, `addressKind`) "
        . "VALUES (?, 'forward', 52.2053000, 0.1218000, 'selftest', ?)", 'ss', [$key, $kind]);

    return $key;
};
$geoThere = static fn (array $keys): int => count(array_filter($keys, static fn (string $k): bool => ge_one(
    'SELECT 1 AS `x` FROM `tblGeocodeCache` WHERE `queryHash` = ?', 's', [$k]) !== null));

$mysqli->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ([[P_GEO, 'Gerda Geo', 'gerda.geo@selftest.invalid'], [P_GEO_Q, 'Quinn Geo', 'quinn.geo@selftest.invalid'],
    [P_GEO_S, 'Sam Share', 'sam.share@selftest.invalid'], [P_GEO_M, 'Mia Merged', 'mia.merged@selftest.invalid'],
    [P_GEO_K, 'Kit Key', 'kit.key@selftest.invalid']] as [$gid, $gname, $gemail]) {
    ge_user($gid, $gname, $gemail);
}
$mysqli->query('SET FOREIGN_KEY_CHECKS = 1');

// ---- the person's own addresses, as the portal holds them ------------------
$geoDirectory = "1 Selftest Row\r\nCambridge";   // stored: a posted form turns each \n into \r\n
$geoBrowser   = "1 Selftest Row\nCambridge";     // sent by the "Look up coordinates" button
ge_q('UPDATE `tblUsers` SET `displayAddress` = ?, `latitude` = 52.2053000, `longitude` = 0.1218000 WHERE `userID` = ?', 'si', [$geoDirectory, P_GEO]);
// Sam shares the same address (a household). Their own record must not change.
ge_q('UPDATE `tblUsers` SET `displayAddress` = ?, `latitude` = 52.2053000, `longitude` = 0.1218000 WHERE `userID` = ?', 'si', [$geoDirectory, P_GEO_S]);
ge_q('UPDATE `tblUsers` SET `displayAddress` = ?, `latitude` = 51.5, `longitude` = -0.1 WHERE `userID` = ?', 'si', ['99 Other Street, Cambridge', P_GEO_Q]);
ge_q('UPDATE `tblUsers` SET `displayAddress` = ? WHERE `userID` = ?', 'si', ["5 Merged Lane\r\nCambridge", P_GEO_M]);
ge_q("UPDATE `tblUsers` SET `isActive` = 0, `emailAddress` = CONCAT('merged-', `userID`, '@merged.invalid') WHERE `userID` = ?", 'i', [P_GEO_M]);
ge_q("INSERT INTO `tblAccountMergeRequest` (`requestID`, `siteID`, `requestedAtUtc`, `expiresAtUtc`, `notBeforeUtc`, `status`) "
    . "VALUES (?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), 'completed')", 'i', [AMR_GEO]);
ge_q("INSERT INTO `tblAccountMergeSide` (`requestID`, `userID`, `side`, `formerEmail`) VALUES (?, ?, 'kept', NULL), (?, ?, 'duplicate', ?)",
    'iiiis', [AMR_GEO, P_GEO, AMR_GEO, P_GEO_M, 'mia.merged@selftest.invalid']);
ge_q("INSERT INTO `tblSmallGroups` (`groupID`, `siteID`, `groupName`, `groupSlug`, `addressLine1`, `city`, `postcode`, `countryCode`, "
    . "`placeEnteredByID`, `hostUserID`, `placeMapAgreed`, `notAHome`) VALUES (?, 1, 'Selftest Geo Group', 'selftest-geo-group', "
    . "'7 Host Way', 'Cambridge', 'CB1 1AA', 'GB', ?, ?, 1, 0)", 'iii', [SG_GEO_P, P_GEO_Q, P_GEO]);
// Quinn's own group, whose place Gerda only TYPED IN: it is Quinn's home, not hers.
ge_q("INSERT INTO `tblSmallGroups` (`groupID`, `siteID`, `groupName`, `groupSlug`, `addressLine1`, `city`, `countryCode`, "
    . "`placeEnteredByID`, `hostUserID`, `placeMapAgreed`, `notAHome`) VALUES (?, 1, 'Selftest Quinn Group', 'selftest-quinn-group', "
    . "'20 Entered Close', 'Cambridge', 'GB', ?, ?, 1, 0)", 'iii', [SG_GEO_Q, P_GEO, P_GEO_Q]);
// A listed place with Gerda as host. The "Look up" button joins the raw box
// values, so the text it sent has a space before the comma.
ge_q("INSERT INTO `tblSmallGroupPlaces` (`siteID`, `groupID`, `placeLabel`, `addressLine1`, `city`, `countryCode`, `hostUserID`, "
    . "`placeEnteredByID`, `placeMapAgreed`, `notAHome`) VALUES (1, ?, 'Gerda home', '12 Oak Road ', 'Cambridge', NULL, ?, ?, 1, 0)",
    'iii', [SG_GEO_P, P_GEO, P_GEO_Q]);
// #1124: a second listed place whose stored country code is not in the portal's
// list. The eraser reads the code from the row and looks under it too.
ge_q("INSERT INTO `tblSmallGroupPlaces` (`siteID`, `groupID`, `placeLabel`, `addressLine1`, `city`, `countryCode`, `hostUserID`, "
    . "`placeEnteredByID`, `placeMapAgreed`, `notAHome`) VALUES (1, ?, 'Gerda abroad', '2 Far Quay', 'Elsewhere', 'QQ', ?, ?, 1, 0)",
    'iii', [SG_GEO_P, P_GEO, P_GEO_Q]);
ge_q("INSERT INTO `tblGiftAidDeclaration` (`siteID`, `donorID`, `status`, `validFrom`, `address`, `postcode`) "
    . "VALUES (1, ?, 'active', '2026-01-01', ?, 'CB3 3GG')", 'is', [P_GEO, "3 Gift Street\r\nCambridge"]);

// ---- the remembered answers ------------------------------------------------
$geoHers = [
    'directory, from the browser\'s line breaks' => $geoSeed($geoBrowser, null, 'home'),
    'directory, looked up as a public place'     => $geoSeed($geoBrowser, null, 'public'),
    'group host, no country'                     => $geoSeed('7 Host Way, Cambridge, CB1 1AA', null, 'home'),
    'group host, limited to the group\'s country' => $geoSeed('7 Host Way, Cambridge, CB1 1AA', 'gb', 'home'),
    'listed place, a space before the comma'     => $geoSeed('12 Oak Road , Cambridge', null, 'home'),
    'listed place, a country code outside the list, as stored (#1124)' => $geoSeed('2 Far Quay, Elsewhere', 'qq', 'home'),
    // Held with a CR LF line break; a look-up from another form would send LF. Only the key's own
    // spacing fold bridges the two for this source (the directory address also has the browser's form tried).
    'Gift Aid declaration'                       => $geoSeed("3 Gift Street\nCambridge, CB3 3GG", null, 'home'),
    'an account merged into hers'                => $geoSeed("5 Merged Lane\nCambridge", null, 'home'),
];
$geoKept = [
    'somebody else\'s home'                         => $geoSeed('99 Other Street, Cambridge', null, 'home'),
    'a home Gerda only typed in, hosted by Quinn'   => $geoSeed('20 Entered Close, Cambridge', 'GB', 'home'),
    'a public venue'                                => $geoSeed('Selftest Venue Hall, Cambridge', null, 'public'),
    'her address limited to a country the portal does not list' => $geoSeed($geoBrowser, 'ZZ', 'home'),
];
$geoPeopleBefore = [
    'Sam' => ge_one('SELECT `displayAddress`, `latitude`, `longitude` FROM `tblUsers` WHERE `userID` = ?', 'i', [P_GEO_S]),
    'Quinn' => ge_one('SELECT `displayAddress`, `latitude`, `longitude` FROM `tblUsers` WHERE `userID` = ?', 'i', [P_GEO_Q]),
    'Quinn group' => ge_one('SELECT `addressLine1`, `hostUserID` FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [SG_GEO_Q]),
];
ge_ok('the premise: before any run every remembered answer is there (' . count($geoHers) . ' of hers, ' . count($geoKept) . ' that are not), and each is under a different key',
    $geoThere(array_values($geoHers)) === count($geoHers) && $geoThere(array_values($geoKept)) === count($geoKept)
    && count(array_unique(array_merge(array_values($geoHers), array_values($geoKept)))) === count($geoHers) + count($geoKept),
    json_encode([$geoThere(array_values($geoHers)), $geoThere(array_values($geoKept))]));

// ---- a delete that cannot be made STOPS the run -----------------------------
$geoAddressesBefore = static fn (): array => [
    ge_one('SELECT `displayAddress` FROM `tblUsers` WHERE `userID` = ?', 'i', [P_GEO])['displayAddress'],
    ge_one('SELECT `addressLine1` FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [SG_GEO_P])['addressLine1'],
    ge_one('SELECT `addressLine1` FROM `tblSmallGroupPlaces` WHERE `hostUserID` = ?', 'i', [P_GEO])['addressLine1'],
];
$geoAddressesWas = $geoAddressesBefore();
ge_request(REQ_GEO, P_GEO, 'gerda.geo@selftest.invalid', 'Gerda Geo', 'processing');
ge_trigger('selftest_gdpr_geo_delete', "CREATE TRIGGER `selftest_gdpr_geo_delete` BEFORE DELETE ON `tblGeocodeCache` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: the delete was made to fail'");
$geoStopped = ge_execute(REQ_GEO, P_GEO);
ge_dropTrigger('selftest_gdpr_geo_delete');
$geoRequest = ge_one('SELECT `status`, `userID` FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [REQ_GEO]);
ge_ok('A DELETE THAT CANNOT BE MADE STOPS THE RUN (it does not merely fail one step): an exception says the request can be run again, and it quotes no address and no key',
    $geoStopped instanceof RuntimeException && str_contains($geoStopped->getMessage(), 'stopped before it finished')
    && str_contains($geoStopped->getMessage(), 'remembered map positions')
    && preg_match('/[0-9a-f]{64}/', $geoStopped->getMessage()) !== 1 && str_contains($geoStopped->getMessage(), 'Selftest Row') === false
    && str_contains($geoStopped->getMessage(), 'selftest: the delete') === false,
    $geoStopped instanceof Throwable ? $geoStopped->getMessage() : json_encode($geoStopped));
ge_ok('...and NOTHING AFTER IT RAN: the request is back at pending review with her number on it, every address she holds is still there to be found, and every remembered answer is still there',
    $geoRequest !== null && $geoRequest['status'] === 'pending_review' && (int) $geoRequest['userID'] === P_GEO
    && $geoAddressesBefore() === $geoAddressesWas && $geoThere(array_values($geoHers)) === count($geoHers),
    json_encode([$geoRequest, $geoAddressesBefore(), $geoThere(array_values($geoHers))]));

// ---- a run in which a LATER step fails, then a second run -------------------
ge_q("UPDATE `tblErasureRequest` SET `status` = 'processing' WHERE `requestID` = ?", 'i', [REQ_GEO]);
ge_trigger('selftest_gdpr_geo_later', "CREATE TRIGGER `selftest_gdpr_geo_later` BEFORE UPDATE ON `tblSmallGroups` "
    . "FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'selftest: this update was made to fail'");
$geoRun1 = ge_execute(REQ_GEO, P_GEO);
ge_dropTrigger('selftest_gdpr_geo_later');
$geoAudit1 = ge_audit(REQ_GEO);
// The catalogue's own line for the table says "retain" (every OTHER row is kept for the
// period); the step's line is the one that says delete or none.
$geoStepLines = static fn (array $audit): array => array_values(array_filter(
    $audit,
    static fn (array $l): bool => $l['tableName'] === 'tblGeocodeCache' && $l['action'] !== 'retain'
));
$geoLines1 = $geoStepLines($geoAudit1);
ge_ok('A LATER STEP FAILS, and the run still ends with the request put back (at least one failed step)',
    is_array($geoRun1) === true && $geoRun1['failed'] >= 1
    && ge_one('SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [REQ_GEO])['status'] === 'pending_review',
    $geoRun1 instanceof Throwable ? $geoRun1->getMessage() : json_encode($geoRun1));
ge_ok('EVERY REMEMBERED ANSWER FOR HER ADDRESSES IS GONE, in every spelling the pages build: the directory address (browser line breaks and public kind), the group host (with and without its country), the listed place (space before the comma), the Gift Aid declaration, and an account merged into hers',
    $geoThere(array_values($geoHers)) === 0, json_encode(array_map(static fn (string $k): int => $geoThere([$k]), $geoHers)));
ge_ok('NOBODY ELSE\'S ANSWER WENT: another member\'s home, a home Gerda only typed in for somebody else, a public venue, and (the stated limit) her own address limited to a country code the portal does not list',
    $geoThere(array_values($geoKept)) === count($geoKept), json_encode(array_map(static fn (string $k): int => $geoThere([$k]), $geoKept)));
ge_ok('A SHARED ADDRESS: the answer went (it is a memo nobody owns), and the other member\'s OWN address, position, and the other person\'s group are exactly as they were',
    ge_one('SELECT `displayAddress`, `latitude`, `longitude` FROM `tblUsers` WHERE `userID` = ?', 'i', [P_GEO_S]) === $geoPeopleBefore['Sam']
    && ge_one('SELECT `displayAddress`, `latitude`, `longitude` FROM `tblUsers` WHERE `userID` = ?', 'i', [P_GEO_Q]) === $geoPeopleBefore['Quinn']
    && ge_one('SELECT `addressLine1`, `hostUserID` FROM `tblSmallGroups` WHERE `groupID` = ?', 'i', [SG_GEO_Q]) === $geoPeopleBefore['Quinn group'],
    json_encode([ge_one('SELECT `displayAddress` FROM `tblUsers` WHERE `userID` = ?', 'i', [P_GEO_S])]));
$geoFirstWalk = null;
foreach ($geoAudit1 as $position => $line) {
    if (in_array($line['tableName'], ['tblUsers', 'tblSmallGroups', 'tblSmallGroupPlaces'], true) === true) {
        $geoFirstWalk = $position;
        break;
    }
}
$geoLineAt = null;
foreach ($geoAudit1 as $position => $line) {
    if ($line['tableName'] === 'tblGeocodeCache' && $line['action'] !== 'retain') {
        $geoLineAt = $position;
        break;
    }
}
ge_ok('ONE audit line, "delete", with the number of rows; it names no address and no key; and it comes BEFORE the table walk\'s first line about an account or a group',
    count($geoLines1) === 1 && $geoLines1[0]['action'] === 'delete' && $geoLines1[0]['recordKey'] === count($geoHers) . ' rows'
    && preg_match('/[0-9a-f]{64}/', (string) $geoLines1[0]['details']) !== 1
    && preg_match('/Selftest Row|Host Way|Oak Road|Gift Street|Merged Lane/', (string) $geoLines1[0]['details']) !== 1
    && $geoFirstWalk !== null && $geoLineAt !== null && $geoLineAt < $geoFirstWalk,
    json_encode([$geoLines1, $geoLineAt, $geoFirstWalk]));

ge_q("UPDATE `tblErasureRequest` SET `status` = 'processing' WHERE `requestID` = ?", 'i', [REQ_GEO]);
$geoRun2 = ge_execute(REQ_GEO, P_GEO);
$geoLines2 = $geoStepLines(ge_audit(REQ_GEO));
ge_ok('A SECOND RUN finishes: the request is completed, the second run found nothing left to delete (its line says none), and the answers deleted by the first run are still gone',
    is_array($geoRun2) === true && $geoRun2['failed'] === 0
    && ge_one('SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [REQ_GEO])['status'] === 'completed'
    && count($geoLines2) === 2 && $geoLines2[1]['action'] === 'none' && $geoThere(array_values($geoHers)) === 0
    && $geoThere(array_values($geoKept)) === count($geoKept),
    $geoRun2 instanceof Throwable ? $geoRun2->getMessage() : json_encode([$geoRun2, $geoLines2]));

// ---- the installation's key cannot be read: the public rows still go --------
ge_q('UPDATE `tblUsers` SET `displayAddress` = ? WHERE `userID` = ?', 'si', ['8 Keyless Lane, Cambridge', P_GEO_K]);
$geoKeyHome   = $geoSeed('8 Keyless Lane, Cambridge', null, 'home');
$geoKeyPublic = $geoSeed('8 Keyless Lane, Cambridge', null, 'public');
ge_request(REQ_GEO_K, P_GEO_K, 'kit.key@selftest.invalid', 'Kit Key', 'processing');
rename($geoKeyFile, $geoKeyFile . '.away');
// #1124: and the key was once replaced, with no old key held any more.
$geoRetired = dirname($geoKeyFile) . DIRECTORY_SEPARATOR . 'retired-keys.json';
file_put_contents($geoRetired, '{"v":1,"keys":[]}');
// #591: a web host's ordinary 30 seconds, which the run must raise for itself.
ini_set('max_execution_time', '30');
try {
    $geoRunK = ge_execute(REQ_GEO_K, P_GEO_K);
} finally {
    rename($geoKeyFile . '.away', $geoKeyFile);
    unlink($geoRetired);
}
$geoRunSeconds = (int) ini_get('max_execution_time');
set_time_limit(0);
$geoLineK = $geoStepLines(ge_audit(REQ_GEO_K));
ge_ok('WITH THE INSTALLATION\'S KEY UNREADABLE the run does not stop: the public-place answer goes, a home answer cannot be looked for and stays (and the line SAYS so, so nobody reads "none" as "nothing was there")',
    is_array($geoRunK) === true && $geoRunK['failed'] === 0 && $geoThere([$geoKeyPublic]) === 0 && $geoThere([$geoKeyHome]) === 1
    && count($geoLineK) === 1 && $geoLineK[0]['action'] === 'delete'
    && str_contains((string) $geoLineK[0]['details'], 'could not be looked for'),
    $geoRunK instanceof Throwable ? $geoRunK->getMessage() : json_encode([$geoRunK, $geoLineK]));
ge_ok('...and where the installation\'s key was replaced and no old key is held, the sealed line says that IF any position for a home was remembered under a lost key it could not be looked for, and does not claim that one was (#1124)',
    count($geoLineK) === 1 && str_contains((string) $geoLineK[0]['details'], 'if any position was remembered for a home under an old key that is no longer held, it could not be looked for')
    && str_contains((string) $geoLineK[0]['details'], 'so some positions') === false,
    json_encode($geoLineK));
ge_ok('A RUN ASKS FOR ITS OWN TIME (#591): started under a 30-second limit, execute() left it at ' . GdprEraser::RUN_SECONDS . ' seconds',
    $geoRunSeconds === GdprEraser::RUN_SECONDS, (string) $geoRunSeconds);
ini_set('max_execution_time', '30');
$geoRefused = GdprEraser::executeVisitorAddress(999999999, P_GEO);
$geoRunSeconds = (int) ini_get('max_execution_time');
set_time_limit(0);
ge_ok('...and so does the run for an e-mail address, which answers a request that is not there as REFUSED rather than throwing (#591, #1032)',
    $geoRunSeconds === GdprEraser::RUN_SECONDS && isset($geoRefused['refused']) === true && $geoRefused['steps'] === 0,
    $geoRunSeconds . ' ' . json_encode($geoRefused));

ge_q("DELETE FROM `tblGeocodeCache` WHERE `queryHash` IN ('" . implode("','", array_merge(array_values($geoHers), array_values($geoKept), [$geoKeyHome, $geoKeyPublic])) . "')");
ge_q('DELETE FROM `tblSmallGroupPlaces` WHERE `groupID` IN (?, ?)', 'ii', [SG_GEO_P, SG_GEO_Q]);
ge_q('DELETE FROM `tblSmallGroups` WHERE `groupID` IN (?, ?)', 'ii', [SG_GEO_P, SG_GEO_Q]);
ge_q('DELETE FROM `tblAccountMergeRequest` WHERE `requestID` = ?', 'i', [AMR_GEO]);
ge_q('DELETE FROM `tblGiftAidDeclaration` WHERE `donorID` = ?', 'i', [P_GEO]);


// =============================================================================
ge_section('LA', 'The last administrator cannot be erased; an ordinary member always can');
// =============================================================================
// Every administrator flag in this throwaway database is taken away for the
// length of this section and put back at the end, so that "the last one" is
// exactly the account made here.
$laAccounts = ge_q('SELECT `userID`, `isAdmin`, `isRootAdmin` FROM `tblUsers` WHERE `isAdmin` = 1 OR `isRootAdmin` = 1');
$laSites    = ge_q('SELECT `userID`, `siteID`, `isSiteAdmin`, `isSiteRootAdmin` FROM `tblUserSites` WHERE `isSiteAdmin` = 1 OR `isSiteRootAdmin` = 1');
ge_q('UPDATE `tblUsers` SET `isAdmin` = 0, `isRootAdmin` = 0');
ge_q('UPDATE `tblUserSites` SET `isSiteAdmin` = 0, `isSiteRootAdmin` = 0');
$laPerson = 97001;
$laMember = 97002;
ge_user($laPerson, 'Lara Last', 'lara.last@selftest.invalid');
ge_user($laMember, 'Mel Member', 'mel.member@selftest.invalid');
ge_q('UPDATE `tblUsers` SET `isAdmin` = 1, `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [$laPerson]);

$laThrew = '';
$laBefore = (int) ge_one('SELECT COUNT(*) AS n FROM `tblErasureRequest` WHERE `userID` = ?', 'i', [$laPerson])['n'];
try {
    GdprEraser::fileRequest(1, $laPerson, true);
} catch (Throwable $e) {
    $laThrew = $e->getMessage();
}
ge_ok('FILING an erasure for the only administrator is refused, says how to appoint another, and no request row is made',
    str_contains($laThrew, 'only switched-on administrator') && str_contains($laThrew, 'Appoint another administrator')
    && (int) ge_one('SELECT COUNT(*) AS n FROM `tblErasureRequest` WHERE `userID` = ?', 'i', [$laPerson])['n'] === $laBefore, $laThrew);

ge_request(970010, $laPerson, 'lara.last@selftest.invalid', 'Lara Last', 'processing');
$laRowBefore = ge_one('SELECT * FROM `tblUsers` WHERE `userID` = ?', 'i', [$laPerson]);
$laRun = ge_execute(970010, $laPerson);
$laLines = ge_audit(970010);
ge_ok('RUNNING a request filed earlier is refused too: nothing on the account changes, the request waits for review again, and the trail says why',
    is_array($laRun) === true && $laRun['changed'] === false && $laRun['failed'] === 1
    && ge_one('SELECT * FROM `tblUsers` WHERE `userID` = ?', 'i', [$laPerson]) === $laRowBefore
    && ge_one('SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = 970010')['status'] === 'pending_review'
    && count($laLines) === 1 && $laLines[0]['action'] === 'failed' && str_contains((string) $laLines[0]['details'], 'only switched-on administrator'),
    $laRun instanceof Throwable ? $laRun->getMessage() : json_encode([$laRun, $laLines]));

ge_ok('an ordinary member is not asked about at all, even while there is only one administrator',
    GdprEraser::whyLastAdministrator($laMember, $mysqli) === null);
$laMemberFiled = null;
try {
    $laMemberFiled = GdprEraser::fileRequest(1, $laMember, true);
} catch (Throwable $e) {
    $laMemberFiled = $e->getMessage();
}
$laMemberRun = null;
if (is_array($laMemberFiled) === true) {
    ge_q("UPDATE `tblErasureRequest` SET `status` = 'processing' WHERE `requestID` = ?", 'i', [(int) $laMemberFiled['requestID']]);
    $laMemberRun = ge_execute((int) $laMemberFiled['requestID'], $laMember);
}
ge_ok('an ordinary member can file and be erased while there is only one administrator',
    is_array($laMemberFiled) === true && is_array($laMemberRun) === true && $laMemberRun['failed'] === 0
    && ge_one('SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = ?', 'i', [(int) $laMemberFiled['requestID']])['status'] === 'completed',
    json_encode([$laMemberFiled, $laMemberRun instanceof Throwable ? $laMemberRun->getMessage() : $laMemberRun]));

// Another administrator is appointed: the same request now runs.
ge_q('UPDATE `tblUsers` SET `isAdmin` = 1, `isRootAdmin` = 1 WHERE `userID` = ?', 'i', [ADMIN]);
ge_ok('once somebody else is appointed, the same account is no longer the last administrator',
    GdprEraser::whyLastAdministrator($laPerson, $mysqli) === null);
ge_q("UPDATE `tblErasureRequest` SET `status` = 'processing' WHERE `requestID` = 970010");
$laRun2 = ge_execute(970010, $laPerson);
ge_ok('and the same request, run again, completes',
    is_array($laRun2) === true && $laRun2['failed'] === 0
    && ge_one('SELECT `status` FROM `tblErasureRequest` WHERE `requestID` = 970010')['status'] === 'completed',
    $laRun2 instanceof Throwable ? $laRun2->getMessage() : json_encode($laRun2));

foreach ($laAccounts as $row) {
    ge_q('UPDATE `tblUsers` SET `isAdmin` = ?, `isRootAdmin` = ? WHERE `userID` = ?', 'iii', [(int) $row['isAdmin'], (int) $row['isRootAdmin'], (int) $row['userID']]);
}
foreach ($laSites as $row) {
    ge_q('UPDATE `tblUserSites` SET `isSiteAdmin` = ?, `isSiteRootAdmin` = ? WHERE `userID` = ? AND `siteID` = ?', 'iiii', [(int) $row['isSiteAdmin'], (int) $row['isSiteRootAdmin'], (int) $row['userID'], (int) $row['siteID']]);
}

ge_finish();
