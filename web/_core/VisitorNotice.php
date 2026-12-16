<?php
// Path: _core/VisitorNotice.php
/**
 * -----------------------------------------------------------------------------
 * Telling the follow-up team that a visitor filled in the welcome form
 * -----------------------------------------------------------------------------
 * WHY THIS EXISTS. The public welcome form (/visit) thanks a visitor and says
 * somebody will be in touch, and nothing used to tell anybody they had come:
 * they waited on the Visitor Tracking board until somebody happened to look.
 *
 * WHO IS TOLD: whoever holds "Follow up first-time visitors"
 * (Capabilities::VISITORS_FOLLOW_UP) in the form's organisation. If nobody
 * holds it, the organisation's administrators (ImportNotifier::recipients(),
 * the portal's existing answer to that), because a message to nobody is the
 * fault this class exists to fix.
 *
 * THE E-MAIL NAMES NOBODY. A visitor's name, address, number and words stay on
 * the page behind a sign-in, and none of them is read here at all. The same
 * shape as ErasureNotice (#1136).
 *
 * IT NEVER THROWS and never changes what the visitor sees. A portal with no
 * mail route set up is an ordinary state, so nothing is logged as an error
 * from here when nothing could be sent.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class VisitorNotice
{
    /**
     * Tell the team that the welcome form of organisation $siteId was sent.
     * Call it once, after the visitor's row has been stored.
     *
     * @return int How many people were e-mailed or had a message kept for them.
     */
    public static function formSent(int $siteId): int
    {
        try {
            $db = App::db();

            $addresses = [];
            foreach (Capabilities::holders($db, $siteId, Capabilities::VISITORS_FOLLOW_UP) as $person) {
                $addresses[] = $person['emailAddress'];
            }
            if (count($addresses) === 0) {
                foreach (ImportNotifier::recipients($db, $siteId) as $person) {
                    $addresses[] = (string) $person['email'];
                }
            }

            $name = Mailer::organisationNameFor($siteId);
            if ($name === '') {
                $name = 'the portal';
            }
            $link = PortalAddress::absolute('visitors', $siteId);
            $body = 'A visitor to ' . $name . " filled in the welcome form, and may be hoping to hear from somebody.\n\n"
                . ($link !== '' ? 'Open Visitor Tracking to see them: ' . $link . "\n\n" : "Open Visitor Tracking in the portal to see them.\n\n")
                . 'This message does not say who they are; the page does.';
            $subject = 'A visitor filled in the welcome form';

            $told = 0;
            $seen = [];
            foreach ($addresses as $address) {
                $key = strtolower($address);
                if (filter_var($address, FILTER_VALIDATE_EMAIL) === false || isset($seen[$key]) === true) {
                    continue;
                }
                $seen[$key] = true;
                try {
                    Mailer::send($address, $subject, $body, [], ['siteId' => $siteId, 'bodyIsText' => true]);
                    $outcome = Mailer::lastOutcome();
                } catch (\Throwable $e) {
                    // One mailbox failing must not stop the others being told.
                    continue;
                }
                if ($outcome === Mailer::OUTCOME_SENT || $outcome === Mailer::OUTCOME_QUEUED || $outcome === Mailer::OUTCOME_HELD) {
                    $told++;
                }
            }

            return $told;
        } catch (\Throwable $e) {
            // Never the fault's own words: they can quote an address.
            error_log('[WebMS-Intra] VisitorNotice: the notice ended with ' . get_class($e));

            return 0;
        }
    }
}
