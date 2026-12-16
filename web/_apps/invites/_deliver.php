<?php
// Path: _apps/invites/_deliver.php
/**
 * Invite Onboarding — e-mail one invitation link, and say what became of it.
 *
 * Shared by invites/save.php (a new invitation) and invites/resend.php ("Send
 * again"), so the two cannot come to differ about how a link is delivered or
 * what counts as sent. Not a page: it has no route.
 *
 * @package   Portal\Invites
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Mailer;

/**
 * @return string 'sent', 'waiting' (kept in the mail queue), or 'hand-over'
 *                (nobody will e-mail it, so the administrator must be shown the link).
 */
function invite_deliver(string $email, string $link, int $days, string $expiresAt, string $message): string
{
    $portalName  = (string) (App::settings()['site']['name'] ?? 'the portal');
    $inviterName = trim((string) (App::user()['fullName'] ?? ''));
    $outcome     = '';
    try {
        Mailer::sendTemplated(
            $email,
            'You\'re invited to ' . $portalName,
            'invite',
            [
                'inviterName' => $inviterName,
                'portalName'  => $portalName,
                'inviteUrl'   => $link,
                'expiresAt'   => 'in ' . $days . ($days === 1 ? ' day' : ' days'),
                'message'     => $message,
            ],
            [],
            // ⏳ Use-by (#592): the moment the invitation itself runs out, as
            //    a moment in UTC. An invitation kept in the mail queue and sent
            //    after that would carry a dead link. ($expiresAt is the same
            //    moment on PHP's own clock.)
            ['expiresAt' => gmdate('Y-m-d H:i:s', (int) strtotime($expiresAt))]
        );
    } catch (\Throwable $ignored) {
        // The invitation row exists; what became of the e-mail is read below.
    }
    $outcome = Mailer::lastOutcome();
    if ($outcome === Mailer::OUTCOME_SENT) {
        return 'sent';
    }
    if ($outcome === Mailer::OUTCOME_QUEUED || $outcome === Mailer::OUTCOME_HELD) {
        return 'waiting';
    }

    return 'hand-over';
}
