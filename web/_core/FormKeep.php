<?php
// Path: web/_core/FormKeep.php
/**
 * -----------------------------------------------------------------------------
 * FormKeep — keep what a person typed when a form is refused, and hand out the
 * per-session key that locks a browser-side draft (#1263 M13, M27; D-273, D-277)
 * -----------------------------------------------------------------------------
 * TWO DIFFERENT THINGS LIVE HERE AND THEY MUST NOT BE MIXED UP.
 *
 * 1. THE REFUSAL KEEP (server side, `keep()` / `take()` / `forget()`).
 *    When the prayer form or the visitor's event-suggestion form is sent back
 *    (a form token that ran out, a missing box, a bad date, a failed
 *    anti-robot check), the words used to be thrown away and the person had to
 *    type them all again. `keep()` puts the typed boxes in the person's own
 *    session; `take()` gives them back ONCE, to the same account in the same
 *    organisation, within fifteen minutes, and deletes them as it does so.
 *    Modelled on `ExpenseRules::claimDraftFrom()` / `draftForForm()`.
 *
 * 2. THE DRAFT KEY (`draftKey()`): a random key made once per session and
 *    printed by header.php for the script `portal-form-keep.js`, which uses it
 *    to ENCRYPT a draft before it is put in the browser's own storage (D-273).
 *    A session that ends takes its key with it, so a draft left on a shared
 *    computer cannot be read by the next person or by the same person signing
 *    in again (new session, new key). There is NO key for a visitor and NO key
 *    for a kiosk browser (`kiosk_user_id`), so no draft is ever kept for them.
 *
 * WHICH FORMS (D-277 for drafts): only the forms listed in `FORMS` below. (The
 * task form is listed for words kept after a refused save only; it has no
 * browser draft.) The anonymous
 * prayer form (`prayer-requests/anonymous*`) promises that nothing links the
 * words to anybody, so it must NEVER appear here — `tools/form-keep-selftest.php`
 * pins that those files do not name this class. Pastoral care notes,
 * safeguarding pages and expense claims are not here either: care notes and
 * safeguarding are too sensitive to leave on any device, and an expense claim
 * already has its own kept draft (`ExpenseRules::DRAFT_SESSION_KEY`).
 *
 * WHAT IT CANNOT DO, said plainly:
 *   - The words sit in the server's session file for up to fifteen minutes (or
 *     until the session ends, if sooner). A person with access to the server's
 *     session folder could read them in that time.
 *   - A refusal for a bad form token also keeps the words. A forged post from
 *     another website can therefore put text into the signed-in person's next
 *     blank form; they must still press Send themselves.
 *   - The draft key is printed in the page, so a script running in the page (a
 *     cross-site-scripting fault) could read it together with the draft. The
 *     encryption protects a draft left behind on a disk, not a hostile page.
 *
 * Takes the session array BY REFERENCE (pass `$_SESSION`) so a test can drive it
 * with an ordinary array and no session at all.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class FormKeep
{
    /** 🔑 Where the kept boxes live in the session. */
    public const SESSION_KEY = 'form_keep';

    /** 🔑 Where the draft key lives in the session. */
    public const DRAFT_KEY_SESSION = 'portal_draft_key';

    /** ⏳ How long a kept refusal may be handed back, in seconds (fifteen minutes). */
    public const USE_BY_SECONDS = 900;

    /** ✂️ The longest any one kept box may be, in characters. */
    public const MAX_FIELD_CHARS = 4000;

    /**
     * 📋 The ONE list of forms that may keep their words, and which boxes.
     *
     * `visitor` says whether a person with no account may have words kept (the
     * suggestion form is open to visitors; the prayer form is members only).
     * A form not named here is refused by `keep()` — which is how the anonymous
     * prayer form, care notes and safeguarding pages stay out.
     *
     * @var array<string, array{fields: list<string>, visitor: bool}>
     */
    public const FORMS = [
        'prayer' => [
            'fields'  => ['subject', 'body', 'visibility', 'isAnonymous'],
            'visitor' => false,
        ],
        // ✍️ A refused task save (#1263 M13, Batch 5). Words kept after a REFUSAL
        //    only, for the same account; the task form has NO saved browser draft
        //    (D-277 is about drafts). `taskID` is kept so the words are handed back
        //    only to the same task's form.
        'task' => [
            'fields'  => ['taskID', 'title', 'description', 'priority', 'dueDate', 'assignedToID',
                          'reminderDate', 'isRecurring', 'recurrenceType', 'recurrenceInterval',
                          'recurrenceEndDate'],
            'visitor' => false,
        ],
        'suggest-event' => [
            'fields'  => ['eventName', 'startDateTime', 'endDateTime', 'categoryID', 'locationName',
                          'description', 'submitterName', 'submitterEmail'],
            'visitor' => true,
        ],
    ];

    /**
     * 🚫 A box whose name says it is a secret is never kept, whatever the list
     * above says: a password, a form token, an anti-robot answer, a file.
     */
    private const NEVER_KEPT = '/pass|csrf|token|captcha|turnstile|secret|file/i';

    /**
     * Keep the typed boxes of a refused form for this person.
     *
     * @param array<string,mixed> $session The session array (pass `$_SESSION`).
     * @param string              $form    A key of `FORMS`.
     * @param array<mixed>        $post    The posted fields (`$_POST`).
     * @param int                 $siteId  The organisation the form belongs to.
     * @param int                 $userId  The signed-in account, 0 for a visitor.
     * @param int|null            $now     Seconds since the epoch (a test passes one).
     *
     * @return bool True when something was kept.
     */
    public static function keep(array &$session, string $form, array $post, int $siteId, int $userId, ?int $now = null): bool
    {
        if (isset(self::FORMS[$form]) === false) {
            return false;
        }
        if ($userId < 0 || ($userId === 0 && self::FORMS[$form]['visitor'] === false)) {
            return false;
        }

        $fields = [];
        foreach (self::FORMS[$form]['fields'] as $name) {
            if (preg_match(self::NEVER_KEPT, $name) === 1) {
                continue;
            }
            $value = $post[$name] ?? null;
            if (is_string($value) === false) {
                continue;
            }
            $fields[$name] = mb_substr(mb_scrub($value, 'UTF-8'), 0, self::MAX_FIELD_CHARS, 'UTF-8');
        }
        if ($fields === []) {
            return false;
        }

        $all = is_array($session[self::SESSION_KEY] ?? null) === true ? $session[self::SESSION_KEY] : [];
        $all[$form] = [
            'siteId'  => $siteId,
            'userId'  => $userId,
            'useBy'   => ($now ?? time()) + self::USE_BY_SECONDS,
            'fields'  => $fields,
        ];
        $session[self::SESSION_KEY] = $all;

        return true;
    }

    /**
     * Give back what was kept for this form — ONCE. It is deleted whether or
     * not it is handed back, so a stale or foreign one cannot linger.
     *
     * Refuses (null) another organisation, another account, a form that no
     * longer allows it, an expired keep, and anything not in the shape `keep()`
     * writes. "Unknown" never matches "unknown": a visitor's 0 matches only a
     * form that allows visitors.
     *
     * @param array<string,mixed> $session The session array (pass `$_SESSION`).
     *
     * @return array<string,string>|null The kept boxes, or null.
     */
    public static function take(array &$session, string $form, int $siteId, int $userId, ?int $now = null): ?array
    {
        $all = $session[self::SESSION_KEY] ?? null;
        if (is_array($all) === false || isset($all[$form]) === false) {
            return null;
        }
        $kept = $all[$form];
        unset($session[self::SESSION_KEY][$form]);
        if ($session[self::SESSION_KEY] === []) {
            unset($session[self::SESSION_KEY]);
        }

        if (isset(self::FORMS[$form]) === false || is_array($kept) === false) {
            return null;
        }
        if ($userId < 0 || ($userId === 0 && self::FORMS[$form]['visitor'] === false)) {
            return null;
        }
        if (($kept['siteId'] ?? null) !== $siteId || ($kept['userId'] ?? null) !== $userId) {
            return null;
        }
        if (is_int($kept['useBy'] ?? null) === false || $kept['useBy'] < ($now ?? time())) {
            return null;
        }
        if (is_array($kept['fields'] ?? null) === false) {
            return null;
        }

        $out = [];
        foreach (self::FORMS[$form]['fields'] as $name) {
            $value = $kept['fields'][$name] ?? null;
            if (is_string($value) === true) {
                $out[$name] = $value;
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * Throw away anything kept for a form (after it saved).
     *
     * @param array<string,mixed> $session The session array (pass `$_SESSION`).
     */
    public static function forget(array &$session, string $form): void
    {
        unset($session[self::SESSION_KEY][$form]);
        if (isset($session[self::SESSION_KEY]) === true && $session[self::SESSION_KEY] === []) {
            unset($session[self::SESSION_KEY]);
        }
    }

    /**
     * The key that locks a browser-side draft, as text; the EMPTY string when
     * no draft may be kept: nobody signed in, or a kiosk browser.
     *
     * Made once per session and kept in it. Sign-out destroys the session (so
     * does a different person signing in: `Auth::beginSessionFor()` empties it),
     * so the next sign-in always gets a fresh key and an older draft cannot be
     * read. The portal's session id is NOT used and never leaves the server.
     *
     * @param array<string,mixed> $session The session array (pass `$_SESSION`).
     */
    public static function draftKey(array &$session): string
    {
        $user = $session['user_id'] ?? null;
        if ((is_int($user) === false && ctype_digit((string) $user) === false) || (int) $user <= 0) {
            return '';
        }
        // 🖥️ A kiosk hand-over puts a real member's account in the session of a
        //    shared screen: no draft there, ever.
        if (isset($session['kiosk_user_id']) === true) {
            return '';
        }
        $key = $session[self::DRAFT_KEY_SESSION] ?? null;
        if (is_string($key) === false || strlen($key) !== 44) {
            $key = base64_encode(random_bytes(32));
            $session[self::DRAFT_KEY_SESSION] = $key;
        }

        return $key;
    }

    /* ---------------------------------------------------------------------- */
    /* 🔌 The same four, on the live session                                  */
    /* ---------------------------------------------------------------------- */
    // Pages call these so that NO page hands the whole session to anything
    // (`tools/audit-checks/check_session_id_not_stored.py` counts four such
    // uses in THIS file and none in a page). Each only forwards to the
    // array version above, which is what the tests drive.

    /** `keep()` on the live session, for the signed-in account (0 for a visitor). */
    public static function keepNow(string $form, array $post, int $siteId): bool
    {
        return self::keep($_SESSION, $form, $post, $siteId, (int) ($_SESSION['user_id'] ?? 0));
    }

    /** `take()` on the live session, for the signed-in account (0 for a visitor). */
    public static function takeNow(string $form, int $siteId): ?array
    {
        return self::take($_SESSION, $form, $siteId, (int) ($_SESSION['user_id'] ?? 0));
    }

    /** `forget()` on the live session. */
    public static function forgetNow(string $form): void
    {
        self::forget($_SESSION, $form);
    }

    /** `draftKey()` on the live session: the empty text unless a draft may be kept. */
    public static function draftKeyNow(): string
    {
        return self::draftKey($_SESSION);
    }
}
