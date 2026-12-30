<?php
// Path: _core/ReturnedMember.php
/**
 * -----------------------------------------------------------------------------
 * ReturnedMember: what it means that an offboarded person has COME BACK 🔙
 * -----------------------------------------------------------------------------
 * The ONE place that decides what coming back means: administrator rights over
 * the whole portal are removed (D-305), the return of an offboarded person is
 * recorded and any erasure request still waiting for them is cancelled (#1152). There
 * are THREE routes that switch an account back on: the Rehire button
 * (`offboarding/rehire.php`), the Active tick on Admin, Users
 * (`admin/users/save.php`) and the users API (`users/api/update.php`). All
 * three call `comeBack()`. Routes with their own rules are how it went wrong:
 * until #1152 the Active tick left a waiting erasure request alive, and until
 * #1283 the API did too and every route gave old powers back.
 *
 * It also holds the ONE rule for the undo window (#1054): `undoWindowOpen()`.
 *
 * CALL IT INSIDE THE CALLER'S TRANSACTION, after the account has been switched
 * on, so that a failure rolls the whole return back and the request is never
 * left cancelled over an account that stayed off.
 *
 * WHAT IT DOES
 *   1. Fills `rehiredAt` / `rehiredByID` on the offboarding row(s) still open:
 *      the one named (Rehire) or, with none named, every open row of the person
 *      (the tick says nothing about which departure it undoes, and a person
 *      who is back has not left any of them).
 *   2. If a row was marked, cancels the person's erasure request that is still
 *      WAITING (`pending_review`), in one conditional statement. One already at
 *      `processing` is being carried out and is left alone: taking it back
 *      would leave a half-erased account marked cancelled.
 *
 * WHY STEP 2 ONLY FOLLOWS STEP 1. A person suspended and switched back on who
 * was NEVER offboarded may have filed an erasure request of their own; ticking
 * Active is not a decision to cancel it. With no open offboarding row there is
 * nothing this class is entitled to undo. (Rehire always names a row, so it
 * always cancels, as it did before.)
 *
 * SESSIONS. Nothing here is needed to end an old session: offboarding itself
 * raises the account's `signInVersion` (`Auth::endOtherSessionsOf()`, #1155),
 * so a browser signed in before the offboarding stays refused after the return.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1152
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class ReturnedMember
{
    /** The fault record() throws while an erasure run is under way; the API turns it into a 409. */
    public const BUSY = 'an erasure run is already under way for this account';

    /**
     * Said to the administrator, and (lower-cased) kept in the activity record,
     * whenever a tick really was removed. It says nothing about who had it
     * before: the same words serve a tick posted with the very save that
     * switched the account on, which was never given.
     */
    public const PORTAL_WORDS = 'Administrator rights over the whole portal were not given back with the account.';

    /** The `offboarding.undo_window_days` setting; 0 is allowed (no undo), nonsense reads as 7. */
    public static function undoWindowDays(): int
    {
        $days = (int) (App::settings('offboarding.undo_window_days') ?? 7);

        return $days < 0 ? 7 : $days;
    }

    /**
     * ⏳ THE ONE RULE (#1054): the window is open until the offboarding moment
     * plus N × 24 hours. The list, the person's page, Rehire and the nightly
     * sweep all ask this, on PHP's clock, so the sweep can never erase while a
     * page still offers Rehire. Rehire used to count whole calendar days, which
     * allowed up to a day longer than the list showed. With 0 days it is never
     * open. A moment that cannot be read counts as OPEN: the sweep then leaves
     * the person alone, and erasing is the mistake that cannot be taken back.
     *
     * @param string   $offboardedAt `tblOffboarding.offboardedAt`, stored in UTC.
     * @param int|null $now          Unix time; only a test passes it.
     */
    public static function undoWindowOpen(string $offboardedAt, int $days, ?int $now = null): bool
    {
        if ($days <= 0) {
            return false;
        }
        $left = I18n::momentTimestamp($offboardedAt);

        return $left === null || ($now ?? time()) < $left + $days * 86400;
    }

    /**
     * 🔙 Everything that must happen when an account that was OFF has been
     * switched ON. Call it inside the caller's transaction, AFTER the account
     * row has been written, so that whatever that save posted about
     * administrator rights is overruled: giving them back is a second,
     * separate save (D-305).
     *
     * Organisation memberships are NOT touched here: Rehire and the Active tick
     * each switch their own, through Memberships, and the API can only reach an
     * account whose membership is already on.
     *
     * @return array{portalCleared: bool, marked: int, cancelled: int}
     *
     * @throws \RuntimeException BUSY, an erased or merged account, any database
     *                          fault: the caller rolls back.
     */
    public static function comeBack(\mysqli $db, int $userId, ?int $actorId, ?int $offboardingId = null): array
    {
        // 🛡️ A backstop, whoever calls: an erased or merged-away account is never
        //    changed (#977, #1064). Every caller refuses one earlier, in words.
        if (AccountGuard::checkNotErased($userId, 'switch account #' . $userId . ' back on') !== AccountGuard::ALLOW) {
            throw new \RuntimeException('this account is never changed');
        }
        $returned = self::record($db, $userId, $actorId, $offboardingId);

        $stmt = $db->prepare(
            'UPDATE `tblUsers` SET `isAdmin` = 0, `isRootAdmin` = 0 WHERE `userID` = ? AND (`isAdmin` <> 0 OR `isRootAdmin` <> 0)'
        );
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $returned['portalCleared'] = $stmt->affected_rows > 0;
        $stmt->close();

        return $returned;
    }

    /**
     * @param \mysqli  $db           The caller's connection, inside its transaction.
     * @param int      $userId       The account that has come back.
     * @param int|null $actorId      The administrator who brought them back (null: an API key).
     * @param int|null $offboardingId The row being undone (Rehire), or null for "every open row".
     *
     * @return array{marked: int, cancelled: int} Rows marked, requests cancelled.
     */
    public static function record(\mysqli $db, int $userId, ?int $actorId, ?int $offboardingId = null): array
    {
        if ($userId <= 0) {
            return ['marked' => 0, 'cancelled' => 0];
        }

        // 🔒 REFUSE WHILE AN ERASURE RUN IS UNDER WAY (#1152, check round 1). The nightly sweep
        //    claims a request by setting it to `processing` and then erases the account; a
        //    return that landed after the claim used to succeed (nothing here touches a
        //    `processing` request, on purpose: cancelling it would leave a half-erased account
        //    marked cancelled) and the run then erased a member who had just been brought back.
        //    Read with FOR UPDATE inside the caller's transaction, and THROW, so the caller
        //    rolls back: the account stays off and the administrator is told it could not be
        //    saved. A claim made after this transaction began waits for its lock on the account.
        $busy = $db->prepare("SELECT `requestID` FROM `tblErasureRequest` WHERE `userID` = ? AND `status` = 'processing' FOR UPDATE");
        $busy->bind_param('i', $userId);
        $busy->execute();
        $running = $busy->get_result()->fetch_row();
        $busy->close();
        if ($running !== null) {
            throw new \RuntimeException(self::BUSY);
        }

        $marked = 0;
        if ($offboardingId !== null) {
            $stmt = $db->prepare(
                'UPDATE `tblOffboarding` SET `rehiredAt` = NOW(), `rehiredByID` = ? '
                . 'WHERE `offboardingID` = ? AND `userID` = ? AND `rehiredAt` IS NULL'
            );
            $stmt->bind_param('iii', $actorId, $offboardingId, $userId);
        } else {
            $stmt = $db->prepare(
                'UPDATE `tblOffboarding` SET `rehiredAt` = NOW(), `rehiredByID` = ? '
                . 'WHERE `userID` = ? AND `rehiredAt` IS NULL'
            );
            $stmt->bind_param('ii', $actorId, $userId);
        }
        $stmt->execute();
        $marked = (int) $stmt->affected_rows;
        $stmt->close();

        $cancelled = 0;
        if ($marked > 0) {
            $stmt = $db->prepare(
                "UPDATE `tblErasureRequest` SET `status` = 'cancelled' "
                . "WHERE `userID` = ? AND `status` = 'pending_review'"
            );
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $cancelled = (int) $stmt->affected_rows;
            $stmt->close();
        }

        return ['marked' => $marked, 'cancelled' => $cancelled];
    }
}
