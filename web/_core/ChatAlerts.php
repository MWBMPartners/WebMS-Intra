<?php
// Path: _core/ChatAlerts.php
/**
 * -----------------------------------------------------------------------------
 * Chat alerts 💬🔔: short notices in a team chat channel
 * -----------------------------------------------------------------------------
 * An organisation can have the portal post a short notice into a channel of
 * its team chat: Microsoft Teams, Slack or Google Chat. Each of the three
 * gives a channel an "incoming webhook address": a long secret web address
 * that anybody holding it can post into that one channel. The organisation's
 * administrator creates it in the chat tool and pastes it into the portal
 * (Admin, Integrations, Chat alerts).
 *
 * THIS CLASS IS THE ONLY SENDER. A page that wants to tell a channel
 * something calls `ChatAlerts::notify('event.published', [...])` and nothing
 * else; no page builds a message, opens a webhook address or talks to a chat
 * service itself.
 *
 * WHAT A MESSAGE CONTAINS: FIXED WORDS, A COUNT AND A LINK, NOTHING ELSE
 * ----------------------------------------------------------------------
 * A chat channel is read by people who are not necessarily allowed to see
 * what the portal holds, and a chat service keeps what it is sent. So a
 * message never carries a name, a title, an amount or any words a person
 * typed. In particular a prayer request is a person's own words about
 * themselves or somebody else (D-016, #715): the notice says only that "a new
 * prayer request was shared", and only for the "shared with everyone" kind
 * (the caller decides that; it must never call this for a private one).
 * `messageFor()` builds the words from a fixed table; the only caller-supplied
 * facts it accepts are a count (a whole number), one of a few fixed "kinds"
 * and a link. Anything else in the context is ignored, so a caller cannot
 * smuggle a name in by mistake.
 *
 * WHERE THE ADDRESS MAY POINT
 * ---------------------------
 * `checkAddress()` accepts an address only when it is an https address on the
 * chat service's own hosts (and, for Slack and Google Chat, on that service's
 * own path), so this feature cannot be used to make the server call somebody
 * else's machine. The host is compared WHOLE (or as a real sub-name after a
 * dot), so `hooks.slack.com.evil.example`, `evilhooks.slack.com` and
 * `hooks.slack.com@evil.example` are all refused. The address is then sent to
 * ONLY through `SafeFetch::post()` (which checks again where the name leads at
 * the moment of sending, pins the connection, follows no redirect and never
 * records the address).
 *
 * THE ADDRESS IS A SECRET
 * -----------------------
 * It is stored sealed (`SecretSettings::seal()`), never printed back, never
 * logged and never put in an error or an activity line. The admin page shows
 * the chat service's host name and nothing after it. A failed send leaves ONE
 * fixed word (`RESULT_WORDS`) on the channel's row and nothing else.
 *
 * A FAILED SEND NEVER BREAKS THE ACTION THAT CAUSED IT
 * ----------------------------------------------------
 * `notify()` never throws. It does not send at once: it remembers the notice
 * and sends it when the page has finished (a shutdown function), after asking
 * the web server to close the visitor's connection where it can
 * (`fastcgi_finish_request()`), so a slow chat service never makes somebody
 * wait. There is a short timeout, at most `MAX_CHANNELS_PER_NOTICE` channels
 * are tried for one notice. A notice that could not be delivered because the chat
 * service was unreachable or too slow is kept in `tblChatAlertRetry` and tried again
 * by the webhook retry job (`retryDue()`); any other failure is not retried. A missed chat notice is a
 * convenience lost, not data lost.
 *
 * WHAT THIS CANNOT DO
 * -------------------
 * - It cannot tell whether anybody READ the notice, or whether the chat tool
 *   showed it: a 200 from the chat service means "accepted".
 * - Microsoft changes how Teams addresses look from time to time; the list of
 *   Teams hosts (`TEAMS_HOSTS`) is the one place to change then.
 * - It cannot prove an address belongs to the organisation: whoever holds a
 *   valid address can post into that channel, which is the chat service's own
 *   model.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class ChatAlerts
{
    /** The three chat services, by the word stored on a channel. */
    public const SERVICES = [
        'teams'      => 'Microsoft Teams',
        'slack'      => 'Slack',
        'googlechat' => 'Google Chat',
        // 💬 WhatsApp is different in kind: there is no incoming-webhook address.
        //    The portal posts through Meta's official WhatsApp Business Platform
        //    (the Groups API) into ONE group the organisation's own business
        //    number created, which holds at most eight people. The "address" is
        //    one pasted line, `phoneNumberId|groupId|accessToken`, sealed like
        //    any other. It cannot post into an existing community, channel or
        //    broadcast list (Meta offers no way), and it is for urgent TEAM
        //    messages only; public messages go through the approval page.
        'whatsapp'   => 'WhatsApp group (small team)',
    ];

    /** The one host the WhatsApp business service is reached at, and the version of its address. */
    public const WHATSAPP_HOST    = 'graph.facebook.com';
    public const WHATSAPP_VERSION = 'v21.0';

    /**
     * What a channel can be told about, by key. Each is OFF for a new channel.
     * `label` and `help` are what the admin page prints; the words that go to
     * the chat are in `messageFor()`, never here.
     *
     * @var array<string, array{label: string, help: string, route: string}>
     */
    public const EVENTS = [
        'event.published'  => ['label' => 'A new event is published',
                               'help'  => 'Says that an event was published, with a link to the calendar.',
                               'route' => 'calendar'],
        'event.changed'    => ['label' => 'An event is cancelled or moved',
                               'help'  => 'Says that an event was cancelled, postponed or moved, with a link to the calendar. It does not say which event.',
                               'route' => 'calendar'],
        'prayer.shared'    => ['label' => 'A prayer request is shared with everyone',
                               'help'  => 'Says only that a new prayer request was shared, with a link. The request\'s words and who sent it are never sent. Private requests are never announced, and anonymous ones only through the separate switch below.',
                               'route' => 'prayer-requests'],
        'prayer.anonymous' => ['label' => 'An ANONYMOUS prayer request is shared with everyone',
                               'help'  => 'Says only that a new prayer request was shared, with a link, exactly as above, for requests whose sender chose to stay anonymous. Off for every channel unless you switch it on (the owner\'s choice, D-257). Think before you do: a notice that appears just after a request is posted can let people in your team guess who sent it. The wording itself never says it was anonymous and never names anybody.',
                               'route' => 'prayer-requests'],
        'expense.waiting'  => ['label' => 'An expense claim is waiting for approval',
                               'help'  => 'Says that a claim is waiting, with a link. No amount and no name.',
                               'route' => 'expenses/approve'],
        'visitor.waiting'  => ['label' => 'A new visitor is waiting for follow-up',
                               'help'  => 'Says how many new visitors are waiting, with a link. No names.',
                               'route' => 'visitors'],
        'urgent.text'      => ['label' => 'An emergency or critical-alert text message is sent',
                               'help'  => 'Says that an urgent text message was just sent to the congregation, with a link to the portal. The words of the text are never sent to the chat, only that it went out.',
                               'route' => ''],
        'rota.changed'     => ['label' => 'A duty on the rota is added, changed or swapped',
                               'help'  => 'Says that a duty was added, changed or swapped, with a link to the rota. It does not say which duty, which day or who.',
                               'route' => 'rota'],
        'service.reminder' => ['label' => 'Events are coming up soon',
                               'help'  => 'Says how many events are coming up soon, with a link to the calendar.',
                               'route' => 'calendar'],
    ];

    /** The word kept on a channel after a send. Never anything the other server said. */
    public const RESULT_WORDS = [
        'sent'          => 'The chat service accepted the message.',
        'bad-address'   => 'The address is not an address this chat service uses.',
        'refused'       => 'The portal would not send to that address: it leads somewhere private, or its name could not be found.',
        'unreachable'   => 'The chat service could not be reached.',
        'too-slow'      => 'The chat service took too long to answer.',
        'rejected'      => 'The chat service answered but did not accept the message. The address may have been deleted or switched off in the chat tool.',
        'not-set-up'    => 'The portal could not read the saved address. Save it again.',
        'no-curl'       => 'This server cannot make outside web requests.',
        'failed'        => 'The message could not be sent.',
    ];

    /** Most channels one notice is sent to, so one busy action cannot take long. */
    public const MAX_CHANNELS_PER_NOTICE = 6;

    /** Most channels an organisation may keep. */
    public const MAX_CHANNELS = 10;

    /** Seconds to wait for a chat service in all, and to connect. */
    public const TIMEOUT_SECONDS = 5;
    public const CONNECT_SECONDS = 3;

    /** Longest address kept. The column holds the sealed text, which is longer. */
    public const MAX_ADDRESS_LENGTH = 500;

    /**
     * Host rules. An entry is a whole host name, or (starting with a dot) any
     * real sub-name under it. Microsoft Teams' newer "Workflows" addresses live
     * under logic.azure.com or api.powerplatform.com, its older "connector"
     * addresses under outlook.office.com or webhook.office.com.
     */
    private const TEAMS_HOSTS = ['outlook.office.com', '.webhook.office.com', '.logic.azure.com', '.api.powerplatform.com'];
    private const SLACK_HOSTS = ['hooks.slack.com'];
    private const CHAT_HOSTS  = ['chat.googleapis.com'];

    /** The path a Slack or Google Chat address must start with. */
    private const PATH_PREFIX = ['slack' => '/services/', 'googlechat' => '/v1/spaces/'];

    /** The fixed "kinds" an event.changed notice may say. */
    private const CHANGE_KINDS = ['cancelled', 'postponed', 'moved'];

    /** Every fixed kind word a notice may carry (events and the rota); the only words a retry row may hold. */
    private const KIND_WORDS = ['cancelled', 'postponed', 'moved', 'added', 'changed', 'swapped'];

    /** Results worth another try: the chat service could not be reached in time. The rest will not change by waiting. */
    private const RETRY_WORDS = ['unreachable', 'too-slow', 'failed'];

    /** Tries in all, the first included; then the notice is dropped. */
    public const MAX_ATTEMPTS = 6;

    /** A notice older than this is no longer news, so it is dropped rather than sent late. */
    public const RETRY_KEEP_HOURS = 24;

    /** Longest wait between two tries, in seconds (the first wait is 60 and doubles). */
    public const RETRY_MAX_WAIT = 21600;

    /** @var null|\Closure(string, string, list<string>): array{ok: bool, reason: string} */
    private static ?\Closure $transport = null;

    /** @var list<array{event: string, siteId: int, context: array<string, mixed>}> */
    private static array $pending = [];

    private static bool $flushRegistered = false;

    // =========================================================================
    // 🔎 The address
    // =========================================================================

    /**
     * May this address be used for this chat service? Pure: it looks nothing
     * up, so it can run anywhere. The answer is the address in its one
     * standard spelling, or a plain reason.
     *
     * @return array{ok: bool, url: string, reason: string}
     */
    public static function checkAddress(string $service, string $typed): array
    {
        $no = static fn (string $why): array => ['ok' => false, 'url' => '', 'reason' => $why];
        if (array_key_exists($service, self::SERVICES) === false) {
            return $no('Choose Microsoft Teams, Slack or Google Chat.');
        }
        $typed = trim($typed);
        if ($typed === '') {
            return $no('Paste the address the chat tool gave you.');
        }
        if (strlen($typed) > self::MAX_ADDRESS_LENGTH) {
            return $no('That address is too long to be one of these chat addresses.');
        }
        if ($service === 'whatsapp') {
            $parts = self::whatsappParts($typed);
            if ($parts === null) {
                return $no('Paste three things from your WhatsApp business account, joined by a vertical bar: the phone number ID, the group ID and the access token, like this: 1234567890|GROUPID|TOKEN. The token needs permission to send messages.');
            }

            return ['ok' => true, 'url' => $parts['phoneId'] . '|' . $parts['groupId'] . '|' . $parts['token'], 'reason' => ''];
        }
        $wrong = 'That is not an address ' . self::SERVICES[$service] . ' uses for this. Copy it again from '
            . self::SERVICES[$service] . ' and paste the whole thing.';
        // 🪤 Tricks aimed at a host test: a back slash or a user name before an
        //    "@" make some readers see a different host from the one that is
        //    connected to. Refused outright, before any reading.
        if (preg_match('~^https://~i', $typed) !== 1 || str_contains($typed, '\\') === true) {
            return $no($wrong);
        }
        $afterScheme = substr($typed, 8);
        $authorityEnd = strcspn($afterScheme, '/?#');
        if (str_contains(substr($afterScheme, 0, $authorityEnd), '@') === true) {
            return $no($wrong);
        }
        $normal = SafeFetch::normaliseUrl($typed);
        if ($normal === null || str_starts_with($normal, 'https://') === false) {
            return $no($wrong);
        }
        $parts = parse_url($normal);
        $host  = is_array($parts) === true ? strtolower((string) ($parts['host'] ?? '')) : '';
        $path  = is_array($parts) === true ? (string) ($parts['path'] ?? '') : '';
        if ($host === '' || self::hostBelongsTo($service, $host) === false) {
            return $no($wrong);
        }
        $needs = self::PATH_PREFIX[$service] ?? '';
        if ($needs !== '' && str_starts_with($path, $needs) === false) {
            return $no($wrong);
        }
        if (strlen($normal) > self::MAX_ADDRESS_LENGTH) {
            return $no('That address is too long to be one of these chat addresses.');
        }

        return ['ok' => true, 'url' => $normal, 'reason' => ''];
    }

    /**
     * Split a pasted WhatsApp line into its three parts, or null when any part
     * is not the shape Meta uses. Strict on purpose: the phone number ID goes
     * into the address of the request, so only digits are let through.
     *
     * @return array{phoneId: string, groupId: string, token: string}|null
     */
    public static function whatsappParts(string $typed): ?array
    {
        $bits = explode('|', trim($typed));
        if (count($bits) !== 3) {
            return null;
        }
        [$phone, $group, $token] = array_map('trim', $bits);
        if (preg_match('/^[0-9]{5,30}$/D', $phone) !== 1
            || preg_match('/^[A-Za-z0-9_=.@-]{5,200}$/D', $group) !== 1
            || preg_match('/^[A-Za-z0-9_-]{20,400}$/D', $token) !== 1) {
            return null;
        }

        return ['phoneId' => $phone, 'groupId' => $group, 'token' => $token];
    }

    /** Is this (lower-case) host one this service uses? Whole name, or a real sub-name. */
    public static function hostBelongsTo(string $service, string $host): bool
    {
        if ($service === 'whatsapp') {
            return $host === self::WHATSAPP_HOST;
        }
        $rules = match ($service) {
            'teams'      => self::TEAMS_HOSTS,
            'slack'      => self::SLACK_HOSTS,
            'googlechat' => self::CHAT_HOSTS,
            default      => [],
        };
        foreach ($rules as $rule) {
            if ($rule[0] === '.') {
                // A real sub-name: at least one label before the dot.
                if (strlen($host) > strlen($rule) && str_ends_with($host, $rule) === true) {
                    return true;
                }
            } elseif ($host === $rule) {
                return true;
            }
        }

        return false;
    }

    /** The host name to SHOW for a stored address, or '' (never the secret path). */
    public static function hostToShow(string $address): string
    {
        // A WhatsApp line is not an address: show the business service's host only.
        if (preg_match('/^[0-9]{5,30}\|/', $address) === 1) {
            return self::WHATSAPP_HOST;
        }
        $parts = parse_url($address);

        return is_array($parts) === true ? strtolower((string) ($parts['host'] ?? '')) : '';
    }

    // =========================================================================
    // ✍️ The words
    // =========================================================================

    /**
     * The words of a notice: fixed text, and a count where one is asked for.
     * Context accepted: `count` (whole number), `kind` (one of CHANGE_KINDS).
     * Anything else is ignored. Returns '' for a key that is not offered.
     *
     * @param array<string, mixed> $context
     */
    public static function messageFor(string $event, array $context = []): string
    {
        $count = $context['count'] ?? null;
        $count = is_int($count) === true && $count > 0 && $count < 100000 ? $count : null;
        switch ($event) {
            case 'event.published':
                return 'A new event was published.';
            case 'event.changed':
                $kind = $context['kind'] ?? '';
                if ($kind === 'cancelled') {
                    return 'An event was cancelled.';
                }
                if ($kind === 'postponed') {
                    return 'An event was postponed.';
                }
                if ($kind === 'moved') {
                    return 'An event was moved to a new time.';
                }

                return 'An event was cancelled or moved.';
            case 'prayer.shared':
            case 'prayer.anonymous':
                // The SAME words for both: the notice never says a request was
                // anonymous, and never carries a name or any of its words.
                return 'A new prayer request was shared.';
            case 'urgent.text':
                return 'An urgent text message was just sent to the congregation.';
            case 'rota.changed':
                $what = $context['kind'] ?? '';
                if ($what === 'added') {
                    return 'A duty was added to the rota.';
                }
                if ($what === 'swapped') {
                    return 'Two people agreed to swap a duty on the rota.';
                }
                if ($what === 'changed') {
                    return 'A duty on the rota was changed.';
                }

                return 'The rota was changed.';
            case 'expense.waiting':
                return 'A new expense claim is waiting for approval.';
            case 'visitor.waiting':
                if ($count === null || $count === 1) {
                    return '1 new visitor is waiting for follow-up.';
                }

                return $count . ' new visitors are waiting for follow-up.';
            case 'service.reminder':
                if ($count === null) {
                    return 'Events are coming up soon.';
                }

                return $count === 1 ? '1 event is coming up soon.' : $count . ' events are coming up soon.';
            case 'test':
                return 'This is a test message from the portal. If you can read it, chat alerts are working for this channel.';
        }

        return '';
    }

    /**
     * Is this a link we may put in a message? An ordinary https (or http)
     * address with no spaces and none of the characters chat tools read as
     * mark-up. Anything else is dropped, never repaired.
     */
    public static function linkIsUsable(string $url): bool
    {
        return $url !== ''
            && strlen($url) <= 500
            && preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*)?$#D', $url) === 1;
    }

    /**
     * The body to POST for this chat service. The text is always one of
     * `messageFor()`'s; the link is optional.
     */
    public static function payloadFor(string $service, string $text, string $url = ''): string
    {
        $link = self::linkIsUsable($url) === true ? $url : '';
        $label = 'Open in the portal';
        if ($service === 'slack' || $service === 'googlechat') {
            // Both read <address|words> as a link. `linkIsUsable()` has kept
            // `|`, `<` and `>` out of the address.
            $body = ['text' => $link === '' ? $text : $text . ' <' . $link . '|' . $label . '>'];
        } else {
            $card = [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                'type'    => 'AdaptiveCard',
                'version' => '1.4',
                'body'    => [['type' => 'TextBlock', 'text' => $text, 'wrap' => true]],
            ];
            if ($link !== '') {
                $card['actions'] = [['type' => 'Action.OpenUrl', 'title' => $label, 'url' => $link]];
            }
            $body = [
                'type'        => 'message',
                'attachments' => [[
                    'contentType' => 'application/vnd.microsoft.card.adaptive',
                    'contentUrl'  => null,
                    'content'     => $card,
                ]],
            ];
        }

        return (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    // =========================================================================
    // 📤 Sending
    // =========================================================================

    /**
     * Send one message to one channel's address. NEVER throws and never
     * returns anything but one of `RESULT_WORDS`' keys.
     *
     * @return string One of the keys of RESULT_WORDS.
     */
    public static function deliver(string $service, string $address, string $text, string $url = ''): string
    {
        try {
            // Judged again at the moment of sending, so a row written by hand
            // or restored from somewhere else is held to the same rule.
            $checked = self::checkAddress($service, $address);
            if ($checked['ok'] === false) {
                return 'bad-address';
            }
            $headers = ['Content-Type: application/json', 'User-Agent: WebMS-Intra-ChatAlerts/1.0'];
            $target  = $checked['url'];
            if ($service === 'whatsapp') {
                $parts = self::whatsappParts($checked['url']);
                if ($parts === null) {
                    return 'bad-address';
                }
                $link = self::linkIsUsable($url) === true ? ' ' . $url : '';
                $body = (string) json_encode([
                    'messaging_product' => 'whatsapp',
                    'recipient_type'    => 'group',
                    'to'                => $parts['groupId'],
                    'type'              => 'text',
                    'text'              => ['preview_url' => false, 'body' => $text . $link],
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                // The token travels in a header, never in the address.
                $headers[] = 'Authorization: Bearer ' . $parts['token'];
                $target    = 'https://' . self::WHATSAPP_HOST . '/' . self::WHATSAPP_VERSION . '/' . $parts['phoneId'] . '/messages';
            } else {
                $body = self::payloadFor($service, $text, $url);
            }
            if (self::$transport !== null) {
                $answer = (self::$transport)($target, $body, $headers);
            } else {
                $answer = SafeFetch::post($target, $body, $headers, [
                    'timeoutSeconds'        => self::TIMEOUT_SECONDS,
                    'connectTimeoutSeconds' => self::CONNECT_SECONDS,
                    'httpsOnly'             => true,
                    'maxBytes'              => 8192,
                ]);
            }
            if (($answer['ok'] ?? false) === true) {
                return 'sent';
            }
            return match ((string) ($answer['reason'] ?? '')) {
                'refused', 'not-allowed' => 'refused',
                'too-slow'               => 'too-slow',
                'unreachable'            => 'unreachable',
                'http-status'            => 'rejected',
                'no-curl'                => 'no-curl',
                default                  => 'failed',
            };
        } catch (\Throwable) {
            // Nothing from the exception is kept: its words can quote the address.
            return 'failed';
        }
    }

    /**
     * TEST ONLY. Replaces the web request with a function taking the address,
     * the body and the header lines and answering `['ok' => bool, 'reason' =>
     * string]`; null puts the real one back. Nothing under web/ calls it.
     */
    public static function useTransportForTests(?\Closure $transport): void
    {
        self::$transport = $transport;
    }

    /**
     * Tell the channels of an organisation about something. Never throws and
     * never waits: the sending happens when the page is done. A page calls
     * this AFTER its own work is saved, and ignores the result.
     *
     * @param array<string, mixed> $context `count`, `kind`; see messageFor().
     */
    public static function notify(string $event, array $context = [], ?int $siteId = null): void
    {
        try {
            if (array_key_exists($event, self::EVENTS) === false) {
                return;
            }
            $siteId ??= Site::id();
            if (AppRegistry::isEnabledForSite('chat-alerts', $siteId) === false) {
                return;
            }
            self::$pending[] = ['event' => $event, 'siteId' => $siteId, 'context' => $context];
            if (self::$flushRegistered === false) {
                self::$flushRegistered = true;
                register_shutdown_function(static function (): void {
                    ChatAlerts::flush();
                });
            }
        } catch (\Throwable) {
            // A chat notice is never worth breaking the action for.
        }
    }

    /**
     * Send what has been asked for. Runs as the page ends; public so a
     * scheduled job that does not end like a page can call it. Never throws.
     */
    public static function flush(): void
    {
        $work = self::$pending;
        self::$pending = [];
        if (count($work) === 0) {
            return;
        }
        try {
            // Let the visitor's page finish first where the server allows it.
            if (function_exists('fastcgi_finish_request') === true) {
                @fastcgi_finish_request();
            }
            @ignore_user_abort(true);
            \Portal\Core\TimeLimit::atLeast(40);
            foreach ($work as $item) {
                self::sendNotice($item['event'], $item['siteId'], $item['context']);
            }
        } catch (\Throwable) {
            // See notify().
        }
    }

    /**
     * One notice to every channel of the organisation that asked for it.
     *
     * @param array<string, mixed> $context
     */
    private static function sendNotice(string $event, int $siteId, array $context): void
    {
        global $mysqli;
        $db = $mysqli ?? null;
        if (($db instanceof \mysqli) === false) {
            return;
        }
        $text = self::messageFor($event, $context);
        if ($text === '') {
            return;
        }
        $url = PortalAddress::absolute((string) (self::EVENTS[$event]['route'] ?? ''), $siteId);
        $stmt = $db->prepare(
            'SELECT `channelID`, `service`, `webhookSealed`, `eventKeys` FROM `tblChatAlertChannel` '
            . 'WHERE `siteID` = ? AND `isActive` = 1 ORDER BY `channelID` LIMIT 50'
        );
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $tried = 0;
        foreach ($rows as $row) {
            if (in_array($event, self::splitEvents((string) $row['eventKeys']), true) === false) {
                continue;
            }
            if ($tried >= self::MAX_CHANNELS_PER_NOTICE) {
                break;
            }
            $tried++;
            $address = SecretSettings::open((string) $row['webhookSealed']);
            $word    = $address === null ? 'not-set-up' : self::deliver((string) $row['service'], $address, $text, $url);
            self::recordResult($db, (int) $row['channelID'], $siteId, $word);
            if (in_array($word, self::RETRY_WORDS, true) === true) {
                self::keepForRetry($db, (int) $row['channelID'], $event, $context);
            }
        }
    }

    /**
     * Keep a notice that could not be delivered, for another try. Stores only the
     * channel, the notice key, one fixed kind word and a whole number: the words
     * are built again from those, so nothing a person typed can be kept here.
     * Never throws; a notice that cannot be kept is simply lost, as before.
     *
     * @param array<string, mixed> $context
     */
    private static function keepForRetry(\mysqli $db, int $channelId, string $event, array $context): void
    {
        try {
            $kind  = is_string($context['kind'] ?? null) === true && in_array($context['kind'], self::KIND_WORDS, true) === true ? (string) $context['kind'] : '';
            $count = is_int($context['count'] ?? null) === true && $context['count'] > 0 && $context['count'] < 100000 ? (int) $context['count'] : null;
            $stmt = $db->prepare(
                'INSERT INTO `tblChatAlertRetry` (`channelID`, `eventKey`, `kindWord`, `countValue`, `attemptCount`, `nextRetryAt`) '
                . 'VALUES (?, ?, ?, ?, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 60 SECOND))'
            );
            if ($stmt !== false) {
                $stmt->bind_param('issi', $channelId, $event, $kind, $count);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable) {
        }
    }

    /**
     * The retry sweep, called by the webhook retry job. Picks notices whose time has
     * come, claims each one so two overlapping runs never send it twice, checks the
     * channel still exists, is switched on and still wants that notice, sends it, and
     * deletes it when it is delivered, when the failure will not change by waiting,
     * or after MAX_ATTEMPTS tries. Notices older than RETRY_KEEP_HOURS are dropped.
     * Never throws.
     *
     * @return array{checked: int, delivered: int, retryLater: int, dropped: int}
     */
    public static function retryDue(?\mysqli $db = null): array
    {
        $out = ['checked' => 0, 'delivered' => 0, 'retryLater' => 0, 'dropped' => 0];
        try {
            if ($db === null) {
                global $mysqli;
                $db = $mysqli ?? null;
            }
            if (($db instanceof \mysqli) === false) {
                return $out;
            }
            $stale = self::RETRY_KEEP_HOURS;
            $old = $db->prepare('DELETE FROM `tblChatAlertRetry` WHERE `createdAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? HOUR)');
            if ($old !== false) {
                $old->bind_param('i', $stale);
                $old->execute();
                $out['dropped'] += max(0, (int) $old->affected_rows);
                $old->close();
            }
            $res = $db->query(
                'SELECT r.`retryID`, r.`eventKey`, r.`kindWord`, r.`countValue`, r.`attemptCount`, '
                . 'c.`channelID`, c.`siteID`, c.`service`, c.`webhookSealed`, c.`eventKeys`, c.`isActive` '
                . 'FROM `tblChatAlertRetry` r JOIN `tblChatAlertChannel` c ON c.`channelID` = r.`channelID` '
                . 'WHERE r.`nextRetryAt` <= UTC_TIMESTAMP() ORDER BY r.`nextRetryAt` LIMIT 20'
            );
            if ($res === false) {
                return $out;
            }
            $rows = $res->fetch_all(MYSQLI_ASSOC);
            $res->free();
            foreach ($rows as $row) {
                $retryId = (int) $row['retryID'];
                // Claim: push the time out 15 minutes in ONE statement; only the run that changes the row sends it.
                $claim = $db->prepare(
                    'UPDATE `tblChatAlertRetry` SET `nextRetryAt` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) '
                    . 'WHERE `retryID` = ? AND `nextRetryAt` <= UTC_TIMESTAMP()'
                );
                if ($claim === false) {
                    continue;
                }
                $claim->bind_param('i', $retryId);
                $claim->execute();
                $won = $claim->affected_rows === 1;
                $claim->close();
                if ($won === false) {
                    continue;
                }
                $out['checked']++;
                $siteId = (int) $row['siteID'];
                $event  = (string) $row['eventKey'];
                $text   = self::messageFor($event, ['kind' => (string) $row['kindWord'], 'count' => $row['countValue'] === null ? null : (int) $row['countValue']]);
                $wanted = (int) $row['isActive'] === 1
                    && $text !== ''
                    && in_array($event, self::splitEvents((string) $row['eventKeys']), true) === true
                    && AppRegistry::isEnabledForSite('chat-alerts', $siteId) === true;
                $address = $wanted === true ? SecretSettings::open((string) $row['webhookSealed']) : null;
                if ($address === null) {
                    self::dropRetry($db, $retryId);
                    $out['dropped']++;
                    continue;
                }
                $url  = PortalAddress::absolute((string) (self::EVENTS[$event]['route'] ?? ''), $siteId);
                $word = self::deliver((string) $row['service'], $address, $text, $url);
                self::recordResult($db, (int) $row['channelID'], $siteId, $word);
                $made = (int) $row['attemptCount'] + 1;
                if ($word === 'sent') {
                    self::dropRetry($db, $retryId);
                    $out['delivered']++;
                } elseif (in_array($word, self::RETRY_WORDS, true) === false || $made > self::MAX_ATTEMPTS) {
                    self::dropRetry($db, $retryId);
                    $out['dropped']++;
                } else {
                    $wait = min(self::RETRY_MAX_WAIT, 60 * (2 ** ($made - 1)));
                    $again = $db->prepare(
                        'UPDATE `tblChatAlertRetry` SET `attemptCount` = ?, `nextRetryAt` = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? SECOND) WHERE `retryID` = ?'
                    );
                    if ($again !== false) {
                        $again->bind_param('iii', $made, $wait, $retryId);
                        $again->execute();
                        $again->close();
                    }
                    $out['retryLater']++;
                }
            }
        } catch (\Throwable) {
        }

        return $out;
    }

    private static function dropRetry(\mysqli $db, int $retryId): void
    {
        $del = $db->prepare('DELETE FROM `tblChatAlertRetry` WHERE `retryID` = ?');
        if ($del !== false) {
            $del->bind_param('i', $retryId);
            $del->execute();
            $del->close();
        }
    }

    /** Keep the one word, and when. Never throws; a failed write is not worth more. */
    public static function recordResult(\mysqli $db, int $channelId, int $siteId, string $word): void
    {
        try {
            if (array_key_exists($word, self::RESULT_WORDS) === false) {
                $word = 'failed';
            }
            $stmt = $db->prepare(
                'UPDATE `tblChatAlertChannel` SET `lastResult` = ?, `lastAttemptAt` = UTC_TIMESTAMP() '
                . 'WHERE `channelID` = ? AND `siteID` = ?'
            );
            if ($stmt !== false) {
                $stmt->bind_param('sii', $word, $channelId, $siteId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable) {
            // See notify().
        }
    }

    // =========================================================================
    // 🧾 The list of events a channel has
    // =========================================================================

    /**
     * The event keys in a stored list, only those still offered.
     *
     * @return list<string>
     */
    public static function splitEvents(string $stored): array
    {
        $keys = [];
        foreach (explode(',', $stored) as $key) {
            $key = trim($key);
            if (array_key_exists($key, self::EVENTS) === true && in_array($key, $keys, true) === false) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * The stored list for a set of posted keys: only offered ones, in the
     * order they are offered, so the same choice always stores the same text.
     *
     * @param mixed $posted
     */
    public static function joinEvents(mixed $posted): string
    {
        $chosen = [];
        if (is_array($posted) === true) {
            foreach ($posted as $key) {
                if (is_string($key) === true) {
                    $chosen[$key] = true;
                }
            }
        }
        $out = [];
        foreach (array_keys(self::EVENTS) as $key) {
            if (isset($chosen[$key]) === true) {
                $out[] = $key;
            }
        }

        return implode(',', $out);
    }
}
