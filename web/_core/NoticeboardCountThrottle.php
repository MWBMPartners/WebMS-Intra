<?php
// Path: _core/NoticeboardCountThrottle.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard counts — one count per session, per notice and kind, per minute (#1257, B3)
 * -----------------------------------------------------------------------------
 * WHY: `api/noticeboard/count` is a plain POST, so anybody signed in could repeat it a thousand times and push a notice's
 * "looked at" figure up. A real reader opens a notice once, follows its link once, takes its file once; repeating the same
 * thing inside a minute is not a second look. So the same session counts the same notice and kind once a minute.
 *
 * WHAT IT KEEPS, and why it is not the counting path: ONLY in the visitor's own session, which already exists and is
 * deleted with it, as "notice and kind -> the second it was last counted". Nothing is written to the database and nothing
 * here is passed on to the counting class: the caller gets a plain yes or no. It is a separate class on purpose,
 * because `tools/audit-checks/check_noticeboard_counts_anonymous.py` forbids the counting files from reading the session at
 * all, and that rule stays exactly as strict. The session, not the person: two members each get their own allowance.
 *
 * WHAT IT CANNOT DO: stop somebody who signs in again for a fresh session each time, or who waits a minute between
 * repeats. It makes inflating a figure slow and tedious, not impossible; the figures are rough by design (D-279).
 * A missing session answers yes (nothing is held back that cannot be remembered), because a missed count is silent and
 * a wrongly refused one would be too.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardCountThrottle
{
    /** Seconds before the same session may count the same notice and kind again. */
    public const WINDOW_SECONDS = 60;

    /** The session key. */
    private const KEY = 'noticeboardCountSeen';

    /**
     * Whether this session may count this notice and kind now; when it may, the moment is remembered.
     *
     * @param int $now Unix seconds (a parameter so a test can pass its own).
     */
    public static function allow(int $posterId, string $kind, int $now): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return true;
        }
        $seen = $_SESSION[self::KEY] ?? [];
        if (is_array($seen) === false) {
            $seen = [];
        }
        // Forget what is older than the window, so the list cannot grow without end.
        foreach ($seen as $k => $at) {
            if (is_int($at) === false || $now - $at >= self::WINDOW_SECONDS || $at > $now) {
                unset($seen[$k]);
            }
        }
        $key = $posterId . ':' . $kind;
        if (isset($seen[$key]) === true) {
            $_SESSION[self::KEY] = $seen;

            return false;
        }
        $seen[$key]          = $now;
        $_SESSION[self::KEY] = $seen;

        return true;
    }
}
