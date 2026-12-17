<?php
// Path: _core/ChatAlerts.php
/**
 * -----------------------------------------------------------------------------
 * Chat alerts: a short message in the organisation's own chat channel 💬🔔
 * -----------------------------------------------------------------------------
 * An organisation's administrator pastes the "incoming webhook" address that a
 * Microsoft Teams, Slack or Google Chat channel gave them, ticks which kinds of
 * event may post there, and presses "Send a test message". From then on the
 * portal posts a short note in that channel when one of the ticked things
 * happens. This class is the ONE place that decides whether, what and where.
 *
 * THE THREE KINDS, AND NOTHING ELSE (KINDS)
 *   announcements  an announcement has been published: its title and a link.
 *   urgent_alerts  an urgent announcement, or an emergency or critical-alert
 *                  text broadcast (Admin, SMS): the words that went out.
 *   rota_changes   a duty on the rota was added, moved or changed hands: the
 *                  role, the day and a link. NEVER who holds it.
 *
 * WHAT MAY NEVER GO TO A CHAT CHANNEL (NEVER)
 *   Prayer requests, thanks and praise, pastoral care, children's check-in,
 *   giving, visitors, decision cards, the member directory, attendance,
 *   expenses, birthdays and anniversaries, discipleship: anything that is
 *   about a PERSON. A chat channel is read by everybody in it, is kept by a
 *   company outside this portal, and cannot be recalled. The rule is kept two
 *   ways. `emit()` accepts only the three kinds above, so a call with any
 *   other name sends nothing; and the self-test (tools/chat-alerts-selftest.php)
 *   reads the source of each of those apps and fails if one mentions this
 *   class. A new kind needs a decision from the owner, never a tidy-up.
 *   Each message is built from a TITLE, a SHORT NOTE and a LINK that the
 *   caller supplies, and the callers supply public words only: an
 *   announcement's title (never its body), a rota role and day (never a name).
 *
 * THE ADDRESS IS A SECRET (#497, #597)
 *   The address itself is the credential: whoever holds it can post in the
 *   channel. It is stored in this organisation's own row of `tblSettings`
 *   (`chatAlerts.address`) with the secret mark set and the text encrypted by
 *   `SecretSettings::seal()`; if it cannot be encrypted NOTHING is stored. It
 *   is read here for ONE organisation by number, never from the merged
 *   settings and never from the installation's row, so no organisation can
 *   post into another's channel. It is never shown again after it is saved
 *   (the page says only that one is set, and for which company), and it is
 *   never written to the activity log, the error log or the queue table. A
 *   failure is recorded as one word from `SafeFetch::POST_REASONS`.
 *
 * WHERE IT MAY GO (SafeFetch, D-102's standard ports)
 *   Only an https address on a host listed in PROVIDERS is accepted, on the
 *   standard port, with no user name or password. Every send goes through
 *   `SafeFetch::post()`, which checks the address AT THE MOMENT OF SENDING,
 *   pins the connection to the checked answer, follows no redirect and reads
 *   none of the reply. The companies are named for members on both privacy
 *   pages through `OutsideServices::USED_BY_ORGANISATION['chatAlerts']`.
 *
 * WHEN A POST FAILS (tblChatAlerts)
 *   The note is queued first and then sent at once. A failure is tried again
 *   by `retryDue()`, which `cron/webhook-retry.php` runs after the webhooks
 *   (the same backoff: 60 seconds doubling, capped at six hours; dead after
 *   six tries). Delivered and dead rows are deleted after 30 days. The queue
 *   holds the note's words and a link, never the address: a retry reads the
 *   organisation's CURRENT address, so a replaced address is used and a
 *   removed one ends the queue for that organisation.
 *
 *   QUIET HOURS DO NOT APPLY. `Sms::NEVER_HELD` exists because a text lands
 *   on one person's phone at night. A channel is not a person and holds
 *   nothing back, so nothing here is delayed for the Sabbath. Urgent alerts
 *   are chosen on their own: an organisation that ticks only "urgent alerts"
 *   hears every urgent one and none of the others.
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

use mysqli;

final class ChatAlerts
{
    // 🔑 =========================================================================
    // The two settings, per organisation
    // ===========================================================================

    /** The secret: the channel's incoming-webhook address. Marked secret, sealed. */
    public const ADDRESS_KEY = 'chatAlerts.address';

    /** The kinds that may post, as a comma-separated list of KINDS keys. */
    public const EVENTS_KEY = 'chatAlerts.events';

    /** What the general settings editor says when it refuses one of the keys. */
    public const LOCKED_MESSAGE = 'Chat alerts are set on Admin, Integrations, Chat alerts, which checks the address, '
        . 'keeps it encrypted and records the change. They cannot be changed here.';

    // 📋 =========================================================================
    // What may post
    // ===========================================================================

    public const KIND_ANNOUNCEMENTS = 'announcements';
    public const KIND_URGENT        = 'urgent_alerts';
    public const KIND_ROTA          = 'rota_changes';

    /**
     * The ONLY kinds that exist. `emit()` refuses any other name.
     *
     * @var array<string, array{name: string, says: string}>
     */
    public const KINDS = [
        self::KIND_ANNOUNCEMENTS => [
            'name' => 'New announcements',
            'says' => 'The title of an announcement when it is published, with a link to it. Never the words of the announcement.',
        ],
        self::KIND_URGENT => [
            'name' => 'Urgent alerts',
            'says' => 'An announcement marked urgent, and an emergency or critical-alert text sent from Admin, SMS: the '
                . 'words that were sent. Whoever types a broadcast is typing for a channel as well, so it is not for names or private details.',
        ],
        self::KIND_ROTA => [
            'name' => 'Rota changes',
            'says' => 'That a duty was added, moved or changed hands: the role and the day, with a link. Never who is on it.',
        ],
    ];

    /**
     * Everything that must NEVER be added to KINDS. The self-test fails if a
     * name here is also a key of KINDS, and if the source of the matching app
     * mentions this class (`NEVER_APPS`).
     *
     * @var list<string>
     */
    public const NEVER = [
        'prayer_requests', 'praise', 'care', 'kids', 'giving', 'visitors', 'salvation', 'directory',
        'attendance', 'expenses', 'milestones', 'discipleship', 'personal',
    ];

    /**
     * The app folders (under `_apps/`) whose source must never name this class.
     *
     * @var list<string>
     */
    public const NEVER_APPS = [
        'prayer-requests', 'praise', 'care', 'kids', 'giving', 'visitors', 'salvation', 'directory',
        'attendance', 'expenses', 'milestones', 'discipleship',
    ];

    // 🏢 =========================================================================
    // The companies
    // ===========================================================================

    public const TEAMS      = 'teams';
    public const SLACK      = 'slack';
    public const GOOGLECHAT = 'googlechat';

    /**
     * Who may be pasted, and the host names their addresses have. A host with a
     * leading dot stands for every name ending in it. These are the ONLY
     * companies the portal posts to; each is also named in
     * `OutsideServices::USED_BY_ORGANISATION['chatAlerts']`, which
     * `tools/audit-checks/check_outside_hosts_named.py` holds to this list.
     *
     * Microsoft changed the Teams address in 2024: a "Workflows" webhook lives
     * on `logic.azure.com` or the Power Platform's `api.powerplatform.com`, and
     * the older Office 365 connector on `webhook.office.com`.
     *
     * @var array<string, array{name: string, company: string, hosts: list<string>}>
     */
    public const PROVIDERS = [
        self::TEAMS => [
            'name'    => 'Microsoft Teams',
            'company' => 'Microsoft',
            'hosts'   => ['.logic.azure.com', '.api.powerplatform.com', '.webhook.office.com'],
        ],
        self::SLACK => [
            'name'    => 'Slack',
            'company' => 'Slack (Salesforce)',
            'hosts'   => ['hooks.slack.com'],
        ],
        self::GOOGLECHAT => [
            'name'    => 'Google Chat',
            'company' => 'Google',
            'hosts'   => ['chat.googleapis.com'],
        ],
    ];

    // 🔁 =========================================================================
    // Sending and trying again
    // ===========================================================================

    /** The most tries one note gets before it is given up on. */
    public const MAX_ATTEMPTS = 6;

    /** How many days a delivered or given-up note stays in the queue. */
    public const KEEP_DAYS = 30;

    /** The longest the title and the note may be, in characters. */
    public const MAX_TITLE = 200;
    public const MAX_TEXT  = 1000;

    /** Seconds one send may take. A note is sent inside the request that caused it. */
    private const TIMEOUT_SECONDS = 8;

    /** The word kept when an organisation has no usable address by the time a retry runs. */
    public const REASON_NOT_SET_UP = 'not-set-up';

    // =========================================================================
    // 🔍 Addresses: which company, and may it be saved
    // =========================================================================

    /**
     * Which company's channel an address belongs to, from its host name alone,
     * or null. Only an `https://` address qualifies, and only a host named in
     * PROVIDERS: anything else is not a chat channel this portal posts to.
     * Pure: no network, no database.
     */
    public static function providerFor(string $address): ?string
    {
        if (preg_match('~^https://~i', $address) !== 1) {
            return null;
        }
        $host = parse_url($address, PHP_URL_HOST);
        if (is_string($host) === false || $host === '') {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));
        foreach (self::PROVIDERS as $key => $provider) {
            foreach ($provider['hosts'] as $suffix) {
                if ($suffix[0] === '.') {
                    // `.logic.azure.com` stands for every name ENDING in it; the bare
                    // name itself is not a channel address.
                    if (str_ends_with($host, $suffix) === true && strlen($host) > strlen($suffix)) {
                        return (string) $key;
                    }
                } elseif ($host === $suffix) {
                    return (string) $key;
                }
            }
        }

        return null;
    }

    /**
     * May this typed address be saved? Returns the address in SafeFetch's one
     * standard spelling (what is stored is what was checked) and the company,
     * or an error in plain words. NEVER puts any part of the address in the
     * error. `refused` is true when SafeFetch said the address leads somewhere
     * it may not, which is worth recording.
     *
     * @return array{url: string, provider: string, error: string, refused: bool}
     */
    public static function checkAddress(string $typed): array
    {
        $typed = trim($typed);
        $fail  = static fn (string $why, bool $refused = false): array => ['url' => '', 'provider' => '', 'error' => $why, 'refused' => $refused];
        if ($typed === '') {
            return $fail('Paste the channel\'s address first.');
        }
        if (mb_strlen($typed) > 2000) {
            return $fail('That address is too long to be a chat channel\'s.');
        }
        $normal = preg_match('~^https://~i', $typed) === 1 ? SafeFetch::normaliseUrl($typed, false) : null;
        $provider = $normal === null ? null : self::providerFor($normal);
        if ($normal === null || $provider === null) {
            return $fail('That does not look like the address of a Microsoft Teams (Workflows), Slack or Google Chat '
                . 'incoming webhook. It must begin https:// and come from one of those companies; see the help page for '
                . 'where to find it.');
        }
        if (mb_strlen($normal) > 1000) {
            return $fail('That address is too long to be a chat channel\'s.');
        }
        if (SafeFetch::check($normal, false)['ok'] === false) {
            return $fail(SafeFetch::REFUSED_MESSAGE, true);
        }

        return ['url' => $normal, 'provider' => $provider, 'error' => '', 'refused' => false];
    }

    // =========================================================================
    // 🗄️ One organisation's settings
    // =========================================================================

    /**
     * What this organisation has set, read for ONE organisation by number from
     * ITS OWN rows (never the installation's row, never the merged settings).
     *
     *   address   the readable address, or '' when none is set or it cannot be read
     *   isSet     a row with something in it exists
     *   readable  false when it exists but this installation's key does not open it
     *   provider  the company the address belongs to, or null
     *   events    the ticked kinds, in the order of KINDS, unknown names dropped
     *
     * @return array{address: string, isSet: bool, readable: bool, provider: ?string, events: list<string>}
     */
    public static function settingsFor(mysqli $db, int $siteId): array
    {
        $out  = ['address' => '', 'isSet' => false, 'readable' => true, 'provider' => null, 'events' => []];
        $stmt = $db->prepare('SELECT `settingKey`, `settingValue`, `isSensitive` FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` IN (?, ?)');
        if ($stmt === false) {
            return $out;
        }
        $a = self::ADDRESS_KEY;
        $e = self::EVENTS_KEY;
        $stmt->bind_param('iss', $siteId, $a, $e);
        $stmt->execute();
        $res = $stmt->get_result();
        $ticked = [];
        while (($row = $res->fetch_assoc()) !== null) {
            $stored = is_string($row['settingValue']) === true ? $row['settingValue'] : '';
            if ($row['settingKey'] === self::ADDRESS_KEY) {
                if ($stored === '') {
                    continue;
                }
                $out['isSet'] = true;
                $plain        = SecretSettings::forReader($row['isSensitive'], $stored);
                // A secret that does not open comes back as the scramble: it is not an address.
                $provider = is_string($plain) === true ? self::providerFor($plain) : null;
                if ($provider === null) {
                    $out['readable'] = false;
                } else {
                    $out['address']  = (string) $plain;
                    $out['provider'] = $provider;
                }
            } else {
                $ticked = array_filter(array_map('trim', explode(',', $stored)), static fn (string $k): bool => $k !== '');
            }
        }
        $stmt->close();
        foreach (array_keys(self::KINDS) as $kind) {
            if (in_array($kind, $ticked, true) === true) {
                $out['events'][] = $kind;
            }
        }

        return $out;
    }

    /**
     * Save one organisation's choice. `$typedAddress` null leaves the stored
     * address alone (the page never shows it, so a blank box means "keep").
     * `$events` replaces the ticked kinds (unknown names are dropped).
     *
     * Nothing is written unless EVERYTHING can be: an address that cannot be
     * encrypted stores nothing and says so. The activity log records that
     * something changed and for which organisation, never the address.
     *
     * @param list<string> $events
     *
     * @return array{saved: bool, message: string, refused: bool}
     */
    public static function save(mysqli $db, int $siteId, ?string $typedAddress, array $events, ?int $userId): array
    {
        $kinds = array_values(array_filter(array_keys(self::KINDS), static fn (string $k): bool => in_array($k, $events, true) === true));
        $sealed  = null;
        $changed = false;
        if ($typedAddress !== null && trim($typedAddress) !== '') {
            $checked = self::checkAddress($typedAddress);
            if ($checked['error'] !== '') {
                if ($checked['refused'] === true) {
                    Logger::activity(
                        'ChatAlertsAddressRefused',
                        'A chat alerts address was refused for organisation #' . $siteId
                        . ' because it points at a private or internal network, or its name could not be found; the address is deliberately not recorded',
                        $userId
                    );
                }

                return ['saved' => false, 'message' => $checked['error'] . ' Nothing was saved.', 'refused' => $checked['refused']];
            }
            $sealed = SecretSettings::seal($checked['url']);
            if ($sealed === null || $sealed === '') {
                return ['saved' => false, 'refused' => false, 'message' => 'This portal could not encrypt the address, so it was not stored. '
                    . 'Nothing was saved. Ask whoever runs the installation to check its key file (Admin, Maintenance, Health).'];
            }
            $changed = true;
        }
        $hasAddress = $changed === true || self::settingsFor($db, $siteId)['isSet'] === true;
        if ($hasAddress === false && $kinds !== []) {
            return ['saved' => false, 'refused' => false, 'message' => 'Paste the channel\'s address before choosing what to post. Nothing was saved.'];
        }

        $db->begin_transaction();
        try {
            if ($sealed !== null) {
                self::put($db, $siteId, self::ADDRESS_KEY, $sealed, 1);
            }
            self::put($db, $siteId, self::EVENTS_KEY, implode(',', $kinds), 0);
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The connection has gone; nothing is left to roll back.
            }
            // The class, never the message: a message can quote what it was handed.
            error_log('ChatAlerts::save() failed (' . get_class($e) . ', code ' . (string) $e->getCode() . ')');

            return ['saved' => false, 'refused' => false, 'message' => 'The chat alerts could not be saved. Nothing was changed.'];
        }
        Logger::activity(
            'ChatAlertsSaved',
            'Chat alerts saved for organisation #' . $siteId . ': posts ' . ($kinds === [] ? 'nothing' : implode(', ', $kinds))
            . ($changed === true ? '; the channel address was replaced (not recorded)' : ''),
            $userId
        );

        return ['saved' => true, 'refused' => false, 'message' => $changed === true
            ? 'Saved. Press "Send a test message" to see it arrive in the channel.'
            : 'Saved.'];
    }

    /**
     * Forget the address and stop posting. Both rows are removed. Queued notes
     * for this organisation are given up on by the next retry (no address).
     *
     * @return array{saved: bool, message: string}
     */
    public static function remove(mysqli $db, int $siteId, ?int $userId): array
    {
        $stmt = $db->prepare('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` IN (?, ?)');
        if ($stmt === false) {
            return ['saved' => false, 'message' => 'The chat alerts could not be removed. Nothing was changed.'];
        }
        $a = self::ADDRESS_KEY;
        $e = self::EVENTS_KEY;
        $stmt->bind_param('iss', $siteId, $a, $e);
        $stmt->execute();
        $stmt->close();
        Logger::activity('ChatAlertsRemoved', 'Chat alerts address removed for organisation #' . $siteId, $userId);

        return ['saved' => true, 'message' => 'The channel address has been removed and nothing will be posted.'];
    }

    /** Write one of this organisation's own settings rows. */
    private static function put(mysqli $db, int $siteId, string $key, string $value, int $secret): void
    {
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, \'\', ?) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `isSensitive` = VALUES(`isSensitive`)'
        );
        if ($stmt === false) {
            throw new \RuntimeException('prepare failed');
        }
        $stmt->bind_param('issi', $siteId, $key, $value, $secret);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * 🔒 May the GENERAL settings editor change, add or delete this key? No:
     * the address would skip the company and address checks, the encryption
     * and the activity log. Compared without regard to capitals, as the
     * database does.
     */
    public static function lockedInGeneralEditor(string $key): bool
    {
        $key = trim($key);

        return strcasecmp($key, self::ADDRESS_KEY) === 0 || strcasecmp($key, self::EVENTS_KEY) === 0;
    }

    // =========================================================================
    // 📣 The three things that post
    // =========================================================================

    /**
     * An announcement has just become visible. An urgent one is the urgent
     * kind; the rest are the announcements kind. Only the TITLE and a link are
     * sent. A post scheduled for a later moment is not sent (nothing wakes
     * this up when its time comes). Never throws.
     */
    public static function announcementPublished(mysqli $db, int $siteId, int $announcementId): void
    {
        try {
            $stmt = $db->prepare(
                'SELECT `title`, `slug`, `priority`, `isPublished`, `publishAt`, `expiresAt` FROM `tblAnnouncements` '
                . 'WHERE `announcementID` = ? AND `siteID` = ? AND `isDeleted` = 0'
            );
            if ($stmt === false) {
                return;
            }
            $stmt->bind_param('ii', $announcementId, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row === null || (int) $row['isPublished'] !== 1) {
                return;
            }
            $now = time();
            if ($row['publishAt'] !== null && strtotime((string) $row['publishAt'] . ' UTC') > $now) {
                return;
            }
            if ($row['expiresAt'] !== null && strtotime((string) $row['expiresAt'] . ' UTC') <= $now) {
                return;
            }
            $urgent = (string) $row['priority'] === 'urgent';
            self::emit(
                $urgent === true ? self::KIND_URGENT : self::KIND_ANNOUNCEMENTS,
                ($urgent === true ? 'Urgent: ' : 'New announcement: ') . (string) $row['title'],
                '',
                PortalAddress::absolute('announcements/view?slug=' . rawurlencode((string) $row['slug']), $siteId),
                $siteId
            );
        } catch (\Throwable $e) {
            error_log('ChatAlerts::announcementPublished() failed (' . get_class($e) . ')');
        }
    }

    /** Announcements waiting for the end of the request: siteID => announcement numbers. @var array<int, list<int>> */
    private static array $afterCommit = [];

    /** Has the end-of-request step been registered? */
    private static bool $shutdownRegistered = false;

    /**
     * The same as `announcementPublished()`, but for a caller that is still
     * INSIDE a database transaction: it only notes the announcement, and the
     * post is made when the request ends, by which time the transaction has
     * committed or rolled back. `announcementPublished()` reads the row, so a
     * rolled-back approval (still unpublished) posts nothing. Never throws.
     */
    public static function announcementPublishedAfterCommit(int $siteId, int $announcementId): void
    {
        self::$afterCommit[$siteId][] = $announcementId;
        if (self::$shutdownRegistered === false) {
            self::$shutdownRegistered = true;
            register_shutdown_function(static function (): void {
                self::flushAfterCommit();
            });
        }
    }

    /** Post what `announcementPublishedAfterCommit()` noted. Public so a test can call it. Never throws. */
    public static function flushAfterCommit(): void
    {
        $waiting            = self::$afterCommit;
        self::$afterCommit  = [];
        try {
            $db = App::db();
            if ($db instanceof mysqli === false) {
                return;
            }
            foreach ($waiting as $siteId => $ids) {
                foreach (array_unique($ids) as $id) {
                    self::announcementPublished($db, (int) $siteId, $id);
                }
            }
        } catch (\Throwable $e) {
            error_log('ChatAlerts::flushAfterCommit() failed (' . get_class($e) . ')');
        }
    }

    /**
     * An emergency or critical-alert text has been broadcast. The kinds that
     * count are the ones `Sms::NEVER_HELD` names (the ONE list of what is
     * urgent enough to ignore quiet hours); any other category is not sent
     * here. Never throws.
     */
    public static function textBroadcast(int $siteId, string $category, string $words): void
    {
        if (in_array($category, Sms::NEVER_HELD, true) === false) {
            return;
        }
        self::emit(self::KIND_URGENT, 'Urgent alert', $words, '', $siteId);
    }

    /**
     * A duty on the rota was added, moved or changed hands. `$what` is a
     * fixed word from the caller ('added', 'changed', 'swapped'). Only the
     * role's name and the day go out; nobody's name does. Never throws.
     */
    public static function rotaChanged(mysqli $db, int $siteId, int $roleTypeId, string $slotDate, string $what): void
    {
        try {
            $stmt = $db->prepare('SELECT `name` FROM `tblRotaRoleType` WHERE `roleTypeID` = ? AND `siteID` = ?');
            if ($stmt === false) {
                return;
            }
            $stmt->bind_param('ii', $roleTypeId, $siteId);
            $stmt->execute();
            $role = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $day = date_create_immutable($slotDate);
            if ($role === null || $day === false) {
                return;
            }
            $what = in_array($what, ['added', 'changed', 'swapped'], true) === true ? $what : 'changed';
            self::emit(
                self::KIND_ROTA,
                'Rota ' . ($what === 'swapped' ? 'swap agreed' : 'duty ' . $what),
                (string) $role['name'] . ' on ' . $day->format('l j F Y') . '.',
                PortalAddress::absolute('rota', $siteId),
                $siteId
            );
        } catch (\Throwable $e) {
            error_log('ChatAlerts::rotaChanged() failed (' . get_class($e) . ')');
        }
    }

    // =========================================================================
    // 📤 Queue, send, try again
    // =========================================================================

    /**
     * Post a note if this organisation has chat alerts set up for `$kind`.
     * Queued first, sent at once, and tried again later on a failure.
     * Returns whether a note was queued. NEVER throws: the caller is a
     * business flow that has already succeeded.
     */
    public static function emit(string $kind, string $title, string $text = '', string $link = '', ?int $siteId = null): bool
    {
        try {
            if (array_key_exists($kind, self::KINDS) === false) {
                return false;
            }
            $db = App::db();
            if ($db instanceof mysqli === false) {
                return false;
            }
            $siteId ??= Site::id();
            $cfg = self::settingsFor($db, $siteId);
            if ($cfg['address'] === '' || in_array($kind, $cfg['events'], true) === false) {
                return false;
            }
            $title = self::clean($title, self::MAX_TITLE);
            $text  = self::clean($text, self::MAX_TEXT);
            $link  = preg_match('~^https://[^\s]{1,480}$~', $link) === 1 ? $link : '';
            if ($title === '') {
                return false;
            }
            $stmt = $db->prepare(
                'INSERT INTO `tblChatAlerts` (`siteID`, `kind`, `title`, `body`, `linkUrl`, `status`, `attemptCount`) '
                . 'VALUES (?, ?, ?, ?, ?, \'pending\', 0)'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('issss', $siteId, $kind, $title, $text, $link);
            $stmt->execute();
            $id = (int) $db->insert_id;
            $stmt->close();
            if ($id < 1) {
                return false;
            }
            self::attempt($db, $id, $cfg['address'], (string) $cfg['provider'], $title, $text, $link, 0);

            return true;
        } catch (\Throwable $e) {
            error_log('ChatAlerts::emit() failed (' . get_class($e) . ', code ' . (string) $e->getCode() . ')');

            return false;
        }
    }

    /**
     * Send a clearly labelled test message for one organisation, NOW, and say
     * what happened. Not queued and not tried again. Never throws; the answer
     * never contains the address.
     *
     * @return array{ok: bool, message: string, reason: string}
     */
    public static function sendTest(mysqli $db, int $siteId, ?int $userId): array
    {
        $cfg = self::settingsFor($db, $siteId);
        if ($cfg['isSet'] === false) {
            return ['ok' => false, 'reason' => self::REASON_NOT_SET_UP, 'message' => 'There is no channel address saved yet. Paste one and press Save first.'];
        }
        if ($cfg['address'] === '') {
            return ['ok' => false, 'reason' => 'unreadable', 'message' => 'The saved address cannot be read by this installation (its encryption key has '
                . 'changed). Paste the address again and press Save.'];
        }
        $name = Site::productName();
        $sent = self::send(
            $cfg['address'],
            (string) $cfg['provider'],
            'Test message from ' . $name,
            'If you can read this, chat alerts are working. No action is needed.',
            ''
        );
        // The word, never the address and never the other company's reply.
        Logger::activity(
            'ChatAlertsTest',
            'A chat alerts test message for organisation #' . $siteId . ' ' . ($sent['ok'] === true ? 'was delivered' : 'failed (' . $sent['reason'] . ')'),
            $userId
        );
        $company = self::PROVIDERS[(string) $cfg['provider']]['name'];

        return $sent['ok'] === true
            ? ['ok' => true, 'reason' => '', 'message' => 'The test message was accepted by ' . $company . '. Look for it in the channel.']
            : ['ok' => false, 'reason' => $sent['reason'], 'message' => 'The test message did not arrive: ' . self::reasonWords($sent['reason'], $company)];
    }

    /**
     * Try again every note that is due, then delete old finished ones. Called
     * by `cron/webhook-retry.php`. NEVER throws.
     *
     * @return array{checked: int, delivered: int, failed: int, dead: int, deleted: int}
     */
    public static function retryDue(): array
    {
        $summary = ['checked' => 0, 'delivered' => 0, 'failed' => 0, 'dead' => 0, 'deleted' => 0];
        try {
            $db = App::db();
            if ($db instanceof mysqli === false) {
                return $summary;
            }
            $max  = self::MAX_ATTEMPTS;
            $stmt = $db->prepare(
                'SELECT `alertID`, `siteID`, `title`, `body`, `linkUrl`, `attemptCount` FROM `tblChatAlerts` '
                . 'WHERE (`status` = \'failed\' AND `attemptCount` < ? AND (`nextRetryAt` IS NULL OR `nextRetryAt` <= NOW())) '
                . '   OR (`status` = \'pending\' AND `createdAt` < DATE_SUB(NOW(), INTERVAL 5 MINUTE)) '
                . 'ORDER BY `createdAt` ASC LIMIT 100'
            );
            if ($stmt === false) {
                return $summary;
            }
            $stmt->bind_param('i', $max);
            $stmt->execute();
            $res  = $stmt->get_result();
            $rows = [];
            while (($row = $res->fetch_assoc()) !== null) {
                $rows[] = $row;
            }
            $stmt->close();

            $cache = [];
            foreach ($rows as $row) {
                $summary['checked']++;
                $siteId = (int) $row['siteID'];
                $cache[$siteId] ??= self::settingsFor($db, $siteId);
                $cfg = $cache[$siteId];
                if ($cfg['address'] === '') {
                    // No address any more: nothing to send to, and nothing will change that by waiting.
                    self::record($db, (int) $row['alertID'], 'dead', 0, self::REASON_NOT_SET_UP, (int) $row['attemptCount']);
                    $summary['dead']++;
                    continue;
                }
                $status = self::attempt(
                    $db,
                    (int) $row['alertID'],
                    $cfg['address'],
                    (string) $cfg['provider'],
                    (string) $row['title'],
                    (string) $row['body'],
                    (string) $row['linkUrl'],
                    (int) $row['attemptCount']
                );
                if (isset($summary[$status]) === true) {
                    $summary[$status]++;
                }
            }

            $keep = self::KEEP_DAYS;
            $del  = $db->prepare(
                'DELETE FROM `tblChatAlerts` WHERE `status` IN (\'delivered\', \'dead\') '
                . 'AND `createdAt` < DATE_SUB(NOW(), INTERVAL ? DAY) LIMIT 500'
            );
            if ($del !== false) {
                $del->bind_param('i', $keep);
                $del->execute();
                $summary['deleted'] = max(0, (int) $del->affected_rows);
                $del->close();
            }
        } catch (\Throwable $e) {
            error_log('ChatAlerts::retryDue() failed (' . get_class($e) . ', code ' . (string) $e->getCode() . ')');
        }

        return $summary;
    }

    /**
     * One attempt at one queued note, recorded on its row. Returns the row's
     * new status: delivered, failed or dead. Never throws.
     */
    private static function attempt(mysqli $db, int $alertId, string $address, string $provider, string $title, string $text, string $link, int $before): string
    {
        $sent  = self::send($address, $provider, $title, $text, $link);
        $count = $before + 1;
        if ($sent['ok'] === true) {
            $status = 'delivered';
        } elseif ($count >= self::MAX_ATTEMPTS) {
            $status = 'dead';
        } else {
            $status = 'failed';
        }
        self::record($db, $alertId, $status, $sent['status'], $sent['ok'] === true ? null : $sent['reason'], $count);

        return $status;
    }

    /** Write an attempt's result on its row. Backoff is worked out by the database's own clock. */
    private static function record(mysqli $db, int $alertId, string $status, int $code, ?string $reason, int $count): void
    {
        try {
            $backoff = $status === 'failed' ? min(21600, 60 * (2 ** $count)) : 0;
            $next    = $status === 'failed' ? 'DATE_ADD(NOW(), INTERVAL ? SECOND)' : 'NULL';
            $stmt    = $db->prepare(
                'UPDATE `tblChatAlerts` SET `status` = ?, `responseCode` = ?, `reason` = ?, `attemptCount` = ?, '
                . '`lastAttemptAt` = NOW(), `nextRetryAt` = ' . $next . ' WHERE `alertID` = ?'
            );
            if ($stmt === false) {
                return;
            }
            if ($status === 'failed') {
                $stmt->bind_param('sisiii', $status, $code, $reason, $count, $backoff, $alertId);
            } else {
                $stmt->bind_param('sisii', $status, $code, $reason, $count, $alertId);
            }
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('ChatAlerts::record() failed (' . get_class($e) . ')');
        }
    }

    /**
     * The one send: build the company's own message shape and post it through
     * `SafeFetch::post()`. https only, standard ports only.
     *
     * @return array{ok: bool, status: int, reason: string}
     */
    private static function send(string $address, string $provider, string $title, string $text, string $link): array
    {
        try {
            $body = json_encode(self::payloadFor($provider, $title, $text, $link), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($body === false) {
                return ['ok' => false, 'status' => 0, 'reason' => 'unreachable'];
            }
            $sent = SafeFetch::post(
                $address,
                $body,
                ['Content-Type: application/json; charset=utf-8', 'User-Agent: WebMS-Intra-ChatAlert/1.0'],
                [
                    'timeoutSeconds'        => self::TIMEOUT_SECONDS,
                    'connectTimeoutSeconds' => 5,
                    'maxBytes'              => 65536,
                    'httpsOnly'             => true,
                    'anyPort'               => false,
                ]
            );

            return ['ok' => $sent['ok'] === true, 'status' => (int) $sent['status'], 'reason' => $sent['ok'] === true ? '' : (string) $sent['reason']];
        } catch (\Throwable $e) {
            // The class, never the message: it can quote the address.
            error_log('ChatAlerts::send() failed (' . get_class($e) . ')');

            return ['ok' => false, 'status' => 0, 'reason' => 'unreachable'];
        }
    }

    /**
     * What each company's channel expects as a body. Pure.
     *
     * @return array<string, mixed>
     */
    public static function payloadFor(string $provider, string $title, string $text, string $link): array
    {
        if ($provider === self::SLACK) {
            // Slack reads &, < and > as its own markup; the rest is shown as typed.
            $esc   = static fn (string $s): string => str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $s);
            $lines = ['*' . $esc($title) . '*'];
            if ($text !== '') {
                $lines[] = $esc($text);
            }
            if ($link !== '') {
                $lines[] = '<' . $esc($link) . '|Open in the portal>';
            }

            return ['text' => implode("\n", $lines)];
        }
        if ($provider === self::GOOGLECHAT) {
            $lines = ['*' . $title . '*'];
            if ($text !== '') {
                $lines[] = $text;
            }
            if ($link !== '') {
                $lines[] = $link;
            }

            return ['text' => implode("\n", $lines)];
        }
        // 🟦 Teams (a Workflows webhook): an adaptive card in a message.
        $body = [['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true]];
        if ($text !== '') {
            $body[] = ['type' => 'TextBlock', 'text' => $text, 'wrap' => true];
        }
        $card = ['type' => 'AdaptiveCard', 'version' => '1.4', 'body' => $body];
        if ($link !== '') {
            $card['actions'] = [['type' => 'Action.OpenUrl', 'title' => 'Open in the portal', 'url' => $link]];
        }

        return ['type' => 'message', 'attachments' => [['contentType' => 'application/vnd.microsoft.card.adaptive', 'content' => $card]]];
    }

    /** Plain words for a failure, for the test button. Never the address or the reply. */
    public static function reasonWords(string $reason, string $company): string
    {
        return match ($reason) {
            'refused'     => 'the address was refused: it points at a private or internal network, or its name could not be found.',
            'not-allowed' => 'the address is written in a way that is not allowed here.',
            'too-slow'    => $company . ' took too long to answer.',
            'unreachable' => $company . ' could not be reached.',
            'http-status' => $company . ' answered with an error. The address may have been deleted or switched off in the channel; make a new one and paste it here.',
            'no-curl'     => 'this server cannot send to outside addresses (the PHP curl extension is missing).',
            default       => 'something went wrong.',
        };
    }

    /**
     * Make a caller's words safe to post: control characters are removed, every
     * run of white space (line breaks included) becomes one space, invalid text
     * is dropped and the length is capped.
     */
    public static function clean(string $words, int $max): string
    {
        $words = mb_convert_encoding($words, 'UTF-8', 'UTF-8');
        $words = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $words);
        $words = (string) preg_replace('/\s+/u', ' ', $words);
        $words = trim($words);

        return mb_strlen($words) > $max ? rtrim(mb_substr($words, 0, $max - 1)) . '…' : $words;
    }
}
