<?php
// Path: _core/WhatsAppPublic.php
/**
 * -----------------------------------------------------------------------------
 * WhatsApp public messages: written, approved by a person, then copied by hand 💬
 * -----------------------------------------------------------------------------
 * A message meant for the public (a WhatsApp community or channel) is written
 * on the admin page, waits for somebody who may approve it, and only once
 * approved is shown ready to copy. THE PORTAL NEVER SENDS IT: WhatsApp offers
 * no official way for software to post into a community, a channel or a
 * broadcast list, so a person pastes it in. Urgent messages to a small team are
 * a different thing and go through Chat alerts (ChatAlerts, service WhatsApp).
 *
 * THIS CLASS IS THE ONE PLACE that decides:
 *   - what a message may say (`checkText()`),
 *   - who may approve one (`whyNotAllowedToDecide()`), which takes FACTS so
 *     the page and the handler cannot disagree (#647) and the handler asks it
 *     again inside its transaction on facts read under the row lock.
 *
 * WHO MAY APPROVE. Holding the `whatsapp.approve` permission is asked by the
 * page and the handler (App::can). On top of that the person who WROTE a
 * message may not approve it, unless the organisation has switched
 * `whatsapp.selfApprove` on (ships OFF) AND the installation does not forbid
 * it: for a rule that only ever makes things stricter the stricter level wins
 * (the installation's value and the organisation's must both say yes).
 *
 * WHAT IT CANNOT DO. It cannot tell whether anyone copied the message, or
 * whether what a person wrote is wise; approval is a person's judgement.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class WhatsAppPublic
{
    /** Longest message kept. WhatsApp itself allows far more; this keeps one message readable. */
    public const MAX_LENGTH = 1000;

    public const PENDING   = 'pending';
    public const APPROVED  = 'approved';
    public const REJECTED  = 'rejected';
    public const WITHDRAWN = 'withdrawn';

    /** Every status the column may hold. */
    public const STATUSES = [self::PENDING, self::APPROVED, self::REJECTED, self::WITHDRAWN];

    /**
     * May this be a message? Trimmed text on success. Control characters other
     * than a line break are refused, never repaired.
     *
     * @return array{ok: bool, text: string, reason: string}
     */
    public static function checkText(string $typed): array
    {
        $text = trim(str_replace("\r\n", "\n", $typed));
        if ($text === '') {
            return ['ok' => false, 'text' => '', 'reason' => 'Write the message first.'];
        }
        if (mb_strlen($text) > self::MAX_LENGTH) {
            return ['ok' => false, 'text' => '', 'reason' => 'A message can be up to ' . self::MAX_LENGTH . ' letters long. Shorten it and try again.'];
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text) === 1) {
            return ['ok' => false, 'text' => '', 'reason' => 'The message holds a character that cannot be shown. Retype it.'];
        }

        return ['ok' => true, 'text' => $text, 'reason' => ''];
    }

    /**
     * Why this person may NOT approve or turn down this message, or '' when
     * they may. Takes facts only. The holding of the permission is asked
     * separately (App::can) by the caller; this is the rest of the rule.
     *
     * @param array{status: string, requestedByID: ?int} $post
     */
    public static function whyNotAllowedToDecide(array $post, int $decidingUserId, bool $selfApproveAllowed): string
    {
        if (($post['status'] ?? '') !== self::PENDING) {
            return 'That message has already been decided, so it cannot be decided again.';
        }
        if ($decidingUserId <= 0) {
            return 'Sign in again to decide this message.';
        }
        $writer = $post['requestedByID'] ?? null;
        if ($writer !== null && (int) $writer === $decidingUserId && $selfApproveAllowed === false) {
            return 'You wrote this message, so somebody else has to approve it. Ask another person who may approve public messages.';
        }

        return '';
    }

    /**
     * May a writer approve their own message here? Both the installation's
     * value and the organisation's must say yes (the stricter level wins), and
     * a value that cannot be read counts as no.
     *
     * @param array<string, mixed> $merged The organisation's merged settings ($SETTINGS).
     */
    public static function selfApproveAllowed(array $merged): bool
    {
        $own = (string) ($merged['whatsapp']['selfApprove'] ?? $merged['whatsapp.selfApprove'] ?? '0');
        $installation = InstallationSettings::known() === true
            ? (string) (InstallationSettings::value('whatsapp.selfApprove') ?? '0')
            : '0';

        return $own === '1' && $installation === '1';
    }
}
