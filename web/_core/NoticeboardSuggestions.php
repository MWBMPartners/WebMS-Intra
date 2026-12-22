<?php
// Path: _core/NoticeboardSuggestions.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — members suggest notices ✋ (#1257, batch B4; D-274, D-281)
 * -----------------------------------------------------------------------------
 * ONE class decides everything about a suggested notice: who may suggest (the
 * rule), the suggestion's life (waiting -> approved, or sent back to the member
 * with a note and sent again), the limit of five waiting per member per board,
 * the private picture that goes with it, and how the board's managers hear.
 *
 * WHAT A SUGGESTION IS. An ordinary notice row kept as a DRAFT (`isDraft` = 1)
 * that also says who suggested it (`suggestedByID`), where it stands
 * (`suggestState`: waiting / returned) and the manager's words to the member
 * (`suggestNote`). Because it is a draft, every surface that already hides a
 * draft — the board, the foyer screen, the public website, the dashboard strip,
 * the alerts — hides it with no change. THE INVARIANT: `suggestState` is not
 * NULL only while `isDraft` is 1. `approve()` is the one place a suggestion
 * stops being one, and the two ways a manager could otherwise flip a draft to
 * live (`NoticeboardManage::saveNotice()` and `setFlag()`) ask
 * `isSuggestion()` and refuse.
 *
 * WHO MAY SUGGEST (D-274). `noticeboard.suggestRule`: `members` (anybody who can
 * see the board), `permission` (only holders of the capability
 * `noticeboard.suggest`, and administrators) or `nobody` (the default).
 * The INSTALLATION's `noticeboard.suggestRuleLimit` is the loosest rule an
 * organisation may choose: the STRICTER of the two wins (D-013), exactly as
 * `NoticeboardEvents` does for sending an event. Nothing unreadable ever loosens
 * it: a fault answers `nobody`.
 *
 * RIGHTS ARE RE-ASKED UNDER THE BOARD'S ROW LOCK, inside the transaction that
 * writes (#647): a manager removed, or a member who lost sight of the board,
 * while a press was waiting is refused, and the five-waiting limit is counted
 * under the same lock so two presses at once cannot make six.
 *
 * THE PICTURE (D-281). A member's picture or video is stored privately
 * (`tblNoticeboardUploads.isPending` = 1): `media.php` and `PublicDoor::media()`
 * serve it only to the member and the board's managers until a manager approves
 * the notice. A picture is cleaned by `ImageClean::persist()` (where it was taken
 * removed; the original kept privately, D-279) exactly as the managers' own
 * upload is.
 *
 * ERASURE. A person's unfinished suggestions (waiting or sent back) are theirs
 * and are removed with their files by `GdprEraser`; an APPROVED notice is the
 * organisation's and only loses its link to them (`suggestedByID` is cleared).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardSuggestions
{
    public const RULE_MEMBERS    = 'members';
    public const RULE_PERMISSION = 'permission';
    public const RULE_NOBODY     = 'nobody';

    /** How loose each rule is: a bigger number is stricter. The stricter of two wins. */
    public const STRICTNESS = [self::RULE_MEMBERS => 1, self::RULE_PERMISSION => 2, self::RULE_NOBODY => 3];

    public const KEY_RULE  = 'noticeboard.suggestRule';
    public const KEY_LIMIT = 'noticeboard.suggestRuleLimit';

    public const STATE_WAITING  = 'waiting';
    public const STATE_RETURNED = 'returned';

    /** Suggestions one member may have WAITING on one board at a time. */
    public const MAX_WAITING = 5;
    public const MAX_NOTE    = 500;
    public const MAX_DETAILS = 2000;
    public const MAX_ALT     = 255;

    /** Sniffed type => stored extension: the same allow-list the managers' own upload uses. */
    public const ALLOWED_MIME_EXT = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'video/mp4' => 'mp4', 'video/webm' => 'webm',
    ];

    /** @var array<string,bool> */
    private static array $readyCache = [];

    public static function forgetCache(): void
    {
        self::$readyCache = [];
    }

    // =========================================================================
    // 1️⃣ Storage in place?
    // =========================================================================

    /** Is migration 501 in place? Files reach a server before anybody presses "Run migrations". */
    public static function ready(\mysqli $db): bool
    {
        $key = (string) spl_object_id($db);
        if (isset(self::$readyCache[$key]) === true) {
            return self::$readyCache[$key];
        }
        $ready = false;
        try {
            if (NoticeboardBoards::ready($db) === true) {
                $a = $db->query("SHOW COLUMNS FROM `tblNoticeboardPosters` LIKE 'suggestState'");
                $b = $db->query("SHOW COLUMNS FROM `tblNoticeboardUploads` LIKE 'isPending'");
                $ready = $a !== false && $b !== false && $a->num_rows > 0 && $b->num_rows > 0;
            }
        } catch (\Throwable $e) {
            $ready = false;
        }
        self::$readyCache[$key] = $ready;

        return $ready;
    }

    // =========================================================================
    // 2️⃣ The rule
    // =========================================================================

    private static function settingRow(\mysqli $db, ?int $siteId, string $key): ?string
    {
        if ($siteId === null) {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL');
            $stmt->bind_param('s', $key);
        } else {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
            $stmt->bind_param('si', $key, $siteId);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['settingValue'];
    }

    /** A rule word; a word nobody recognises is the STRICTEST rule (a bad value must never loosen anything). */
    private static function ruleWord(?string $stored, string $whenMissing): string
    {
        if ($stored === null) {
            return $whenMissing;
        }

        return isset(self::STRICTNESS[$stored]) === true ? $stored : self::RULE_NOBODY;
    }

    /** The loosest rule the installation lets an organisation choose. Installation row only. */
    public static function ruleLimit(\mysqli $db): string
    {
        return self::ruleWord(self::settingRow($db, null, self::KEY_LIMIT), self::RULE_MEMBERS);
    }

    /** The rule this organisation chose (its own row, else the installation's, else nobody), before the limit. */
    public static function chosenRule(\mysqli $db, int $siteId): string
    {
        $own = self::settingRow($db, $siteId, self::KEY_RULE);

        return self::ruleWord($own ?? self::settingRow($db, null, self::KEY_RULE), self::RULE_NOBODY);
    }

    /** The rule in force: the STRICTER of the organisation's choice and the installation's limit. A fault answers nobody. */
    public static function effectiveRule(\mysqli $db, int $siteId): string
    {
        try {
            $chosen = self::chosenRule($db, $siteId);
            $limit  = self::ruleLimit($db);

            return self::STRICTNESS[$chosen] >= self::STRICTNESS[$limit] ? $chosen : $limit;
        } catch (\Throwable $e) {
            return self::RULE_NOBODY;
        }
    }

    /** The rules an organisation may choose under the installation's limit, loosest first. @return list<string> */
    public static function rulesOffered(\mysqli $db): array
    {
        $limit = self::STRICTNESS[self::ruleLimit($db)];
        $out   = [];
        foreach (self::STRICTNESS as $rule => $n) {
            if ($n >= $limit) {
                $out[] = $rule;
            }
        }

        return $out;
    }

    /** @return array{ok:bool, message:string} The ORGANISATION's choice; refused with the reason when outside the limit (#668). */
    public static function saveOrganisation(\mysqli $db, int $siteId, mixed $rule): array
    {
        $rule = is_string($rule) === true ? $rule : '';
        if (in_array($rule, self::rulesOffered($db), true) === false) {
            return ['ok' => false, 'message' => 'That choice is not allowed here. This installation does not let an organisation choose a rule looser than "'
                . self::ruleWords(self::ruleLimit($db)) . '". Nothing was saved.'];
        }
        self::upsert($db, $siteId, self::KEY_RULE, $rule);

        return ['ok' => true, 'message' => 'Saved.'];
    }

    /** @return array{ok:bool, message:string} The installation's loosest rule. A global administrator only. */
    public static function saveInstallation(\mysqli $db, mixed $limit, bool $isRootAdmin): array
    {
        if ($isRootAdmin === false) {
            return ['ok' => false, 'message' => 'Only a global administrator of the whole installation can change this limit. Nothing was saved.'];
        }
        if (is_string($limit) === false || isset(self::STRICTNESS[$limit]) === false) {
            return ['ok' => false, 'message' => 'That choice was not recognised. Nothing was saved.'];
        }
        self::upsert($db, null, self::KEY_LIMIT, $limit);

        return ['ok' => true, 'message' => 'Saved.'];
    }

    private static function upsert(\mysqli $db, ?int $siteId, string $key, string $value): void
    {
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        $default = $value;
        $stmt->bind_param('isss', $siteId, $key, $value, $default);
        $stmt->execute();
        $stmt->close();
    }

    public static function ruleWords(string $rule): string
    {
        return match ($rule) {
            self::RULE_MEMBERS    => 'every member who can see the board may suggest a notice',
            self::RULE_PERMISSION => 'only people with the suggest permission may suggest a notice',
            default               => 'nobody may suggest a notice',
        };
    }

    // =========================================================================
    // 3️⃣ Who may suggest
    // =========================================================================

    /**
     * Why this person may NOT suggest a notice for this board, or '' when they may. A board the person cannot
     * see, or that is not here, always gets the same "not here" answer, so the existence of a board is never
     * told to somebody who cannot open it.
     *
     * @param array<string,mixed>|null $board From `NoticeboardManage::readBoard()` or `NoticeboardBoards::boardFor()`.
     */
    public static function whyNotPropose(\mysqli $db, int $userId, int $siteId, ?array $board): string
    {
        $gone = 'That noticeboard is not here.';
        if ($userId <= 0 || $board === null || (int) $board['siteID'] !== $siteId
            || (string) ($board['kind'] ?? '') !== 'board' || (int) ($board['isArchived'] ?? 0) === 1) {
            return $gone;
        }
        try {
            if (self::ready($db) === false || NoticeboardBoards::maySee($db, $userId, $siteId, $board) === false) {
                return $gone;
            }
            $rule = self::effectiveRule($db, $siteId);
            if ($rule === self::RULE_NOBODY) {
                return 'Members cannot suggest notices for this noticeboard.';
            }
            if ($rule === self::RULE_PERMISSION
                && EventVisibility::isAdminOfSite($db, $userId, $siteId) === false
                && Capabilities::allows($db, $userId, $siteId, Capabilities::NOTICEBOARD_SUGGEST, false) === false) {
                return 'You do not have permission to suggest notices for this noticeboard.';
            }
        } catch (\Throwable $e) {
            return $gone;
        }

        return '';
    }

    public static function mayPropose(\mysqli $db, int $userId, int $siteId, ?array $board): bool
    {
        return self::whyNotPropose($db, $userId, $siteId, $board) === '';
    }

    /** What a manager is told when they try to publish or edit a member's suggestion as an ordinary notice. */
    public static function approveElsewhereWords(): string
    {
        return 'This is a member\'s suggestion. Approve it, or send it back with a note, on the Suggestions page.';
    }

    /** Is this notice an unfinished member suggestion? Asked by the two manager writers that could publish a draft. */
    public static function isSuggestion(\mysqli $db, int $siteId, int $posterId): bool
    {
        if (self::ready($db) === false) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `suggestState` IS NOT NULL');
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $found !== null;
    }

    // =========================================================================
    // 4️⃣ Reading
    // =========================================================================

    private const READ = '`posterID`, `boardID`, `title`, `kicker`, `category`, `scheduleType`, `eventDate`, `weekday`, `eventTime`, `location`, `link`, '
        . '`mediaType`, `mediaUrl`, `canvaUrl`, `thumbUrl`, `details`, `altText`, `suggestState`, `suggestNote`, `suggestedByID`, `revision`, `createdAt`, `updatedAt`';

    /**
     * A member's own unfinished suggestions on one board, newest first.
     *
     * @param array<string,mixed> $board
     * @return list<array<string,mixed>>
     */
    public static function mineOn(\mysqli $db, int $userId, int $siteId, array $board): array
    {
        if (self::ready($db) === false) {
            return [];
        }
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $stmt = $db->prepare(
            'SELECT ' . self::READ . ' FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `suggestedByID` = ? '
            . 'AND `suggestState` IS NOT NULL' . $bw['sql'] . ' ORDER BY `posterID` DESC LIMIT 50'
        );
        $stmt->bind_param('ii' . $bw['types'], $siteId, $userId, ...$bw['params']);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    /**
     * Every suggestion on one board for its managers: waiting first (oldest first, so nobody is left),
     * then those sent back.
     *
     * @param array<string,mixed> $board
     * @return list<array<string,mixed>>
     */
    public static function forManagers(\mysqli $db, int $siteId, array $board): array
    {
        if (self::ready($db) === false) {
            return [];
        }
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $stmt = $db->prepare(
            'SELECT ' . self::READ . ' FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `suggestState` IS NOT NULL'
            . $bw['sql'] . " ORDER BY (`suggestState` = 'waiting') DESC, `posterID` ASC LIMIT 200"
        );
        $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    }

    /** How many suggestions are WAITING for a decision on this board. @param array<string,mixed> $board */
    public static function waitingOn(\mysqli $db, int $siteId, array $board): int
    {
        if (self::ready($db) === false) {
            return 0;
        }
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $stmt = $db->prepare(
            "SELECT COUNT(*) AS n FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `suggestState` = 'waiting'" . $bw['sql']
        );
        $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $stmt->execute();
        $n = (int) $stmt->get_result()->fetch_assoc()['n'];
        $stmt->close();

        return $n;
    }

    /**
     * How many suggestions are waiting on every board this person may decide on: the number the Approvals page and
     * the manage page show. Each board is judged by `mayEditNotices()`, so a board the person does not manage adds nothing.
     *
     * @return array{total:int, boards:list<array{boardID:int, name:string, waiting:int}>}
     */
    public static function waitingFor(\mysqli $db, int $userId, int $siteId): array
    {
        $out = ['total' => 0, 'boards' => []];
        try {
            if (self::ready($db) === false || $userId <= 0) {
                return $out;
            }
            foreach (NoticeboardBoards::manageableBy($db, $userId, $siteId) as $board) {
                if (NoticeboardBoards::mayEditNotices($db, $userId, $siteId, $board) === false) {
                    continue;
                }
                $n = self::waitingOn($db, $siteId, $board);
                if ($n > 0) {
                    $out['boards'][] = ['boardID' => (int) $board['boardID'], 'name' => (string) $board['name'], 'waiting' => $n];
                    $out['total']   += $n;
                }
            }
        } catch (\Throwable $e) {
            return ['total' => 0, 'boards' => []];
        }

        return $out;
    }

    // =========================================================================
    // 5️⃣ Judging the member's form
    // =========================================================================

    /**
     * Turn what a member typed into the values a suggestion is stored with, or say what is wrong. The shared notice
     * judge does the dates, times, link and category; the two longer fields and the video link are judged here.
     *
     * @param array<string,mixed> $in       title, kicker, category, schedule, date, weekday, time, location, link, details, altText, video.
     * @param list<string>|null   $cats     The board's categories.
     * @return array{error:string}|array{values:array<string,mixed>, details:string, altText:string, hasVideoLink:bool}
     */
    public static function judgeForm(array $in, ?array $cats): array
    {
        $str = static fn (string $k): string => is_string($in[$k] ?? null) === true ? (string) $in[$k] : '';
        $details = trim(str_replace("\r\n", "\n", $str('details')));
        $alt     = trim($str('altText'));
        foreach (['details' => $details, 'altText' => $alt, 'video' => $str('video')] as $v) {
            if (preg_match('//u', $v) !== 1 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v) === 1) {
                return ['error' => 'Some of what you typed could not be read as text. Please retype it.'];
            }
        }
        if (mb_strlen($details) > self::MAX_DETAILS) {
            return ['error' => 'The details are too long: at most ' . self::MAX_DETAILS . ' characters.'];
        }
        if (mb_strlen($alt) > self::MAX_ALT) {
            return ['error' => 'The description of the picture is too long: at most ' . self::MAX_ALT . ' characters.'];
        }
        $video = trim($str('video'));
        if ($video !== '' && NoticeboardVideo::parse($video) === null) {
            return ['error' => 'Paste a YouTube or Vimeo link, or leave that box empty.'];
        }
        $send = [
            'title' => $str('title'), 'kicker' => $str('kicker'), 'category' => $str('category'), 'location' => $str('location'),
            'link' => $str('link'), 'schedule' => $str('schedule') === 'weekly' ? 'weekly' : 'once', 'date' => $str('date'),
            'weekday' => $str('weekday'), 'time' => $str('time'), 'colorIndex' => 0, 'aspect' => '4/5', 'serif' => false, 'overlay' => false,
            'image' => $video, 'canva' => '', 'thumb' => '', 'mediaType' => 'image',
        ];
        $judged = NoticeboardPosters::judge($send, $cats === null || $cats === [] ? null : $cats);
        if (isset($judged['error']) === true) {
            return ['error' => $judged['error']];
        }
        // Whatever picture a Vimeo link would show is NOT fetched for a member: the card simply has none.
        return ['values' => $judged['values'], 'details' => $details, 'altText' => $alt, 'hasVideoLink' => $video !== ''];
    }

    // =========================================================================
    // 6️⃣ The picture
    // =========================================================================

    /**
     * Take the file a member attached: refuse what is too big or of a kind a notice cannot show, clean a picture, store it
     * under a random name, and record it as PENDING (private). Nothing but the file and its ledger row are made here.
     *
     * @param array<string,mixed> $file       One `$_FILES` entry.
     * @param bool                $fromUpload False only in a test: the file is copied rather than moved.
     * @return array{ok:bool, error:string, storedName:string, mime:string, size:int, mediaType:string, note:string}
     */
    public static function acceptFile(\mysqli $db, int $userId, int $siteId, array $file, bool $fromUpload = true): array
    {
        $fail = static fn (string $why): array => ['ok' => false, 'error' => $why, 'storedName' => '', 'mime' => '', 'size' => 0, 'mediaType' => '', 'note' => ''];
        $err  = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            return $fail($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE ? 'That file is too big.' : 'The file could not be uploaded. Please try again.');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($fromUpload === true && is_uploaded_file($tmp) === false) {
            return $fail('The file could not be uploaded. Please try again.');
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0) {
            return $fail('That file is empty.');
        }
        $max = (int) App::settings('noticeboard.upload.maxBytes');
        if ($max <= 0) {
            $max = 15728640;
        }
        if ($size > $max) {
            return $fail('That file is too big: the limit is ' . round($max / 1048576, 1) . ' MB.');
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo === false ? false : finfo_file($finfo, $tmp);
        if ($mime === false || isset(self::ALLOWED_MIME_EXT[$mime]) === false) {
            return $fail('That kind of file cannot be shown on a noticeboard. Use a picture (PNG, JPEG, GIF or WebP) or a short video (MP4 or WebM).');
        }
        // 🎞️ D-283: a video FILE is allowed, as sent (ImageClean keeps video as it arrives, so a place it was filmed stays in it).
        $stored = bin2hex(random_bytes(16)) . '.' . self::ALLOWED_MIME_EXT[$mime];
        $dir    = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard';
        if (is_dir($dir) === false) {
            @mkdir($dir, 0755, true);
        }
        $dest = $dir . DIRECTORY_SEPARATOR . $stored;
        $put  = ImageClean::persist($tmp, $dest, $mime, $fromUpload);
        if ($put['ok'] === false) {
            return $fail('The file could not be saved. Please try again.');
        }
        $stmt = $db->prepare('INSERT INTO `tblNoticeboardUploads` (`siteID`, `storedName`, `mimeType`, `fileSize`, `createdByID`, `isPending`) VALUES (?, ?, ?, ?, ?, 1)');
        $stmt->bind_param('issii', $siteId, $stored, $mime, $put['size'], $userId);
        $ok = $stmt->execute();
        $stmt->close();
        if ($ok === false) {
            self::removeFiles($stored);
            return $fail('The file could not be saved. Please try again.');
        }

        return [
            'ok' => true, 'error' => '', 'storedName' => $stored, 'mime' => $mime, 'size' => $put['size'],
            'mediaType' => str_starts_with($mime, 'video/') === true ? 'video' : 'image',
            'note' => $put['status'] === ImageClean::CLEANED ? 'Hidden details were removed from your picture.' : (string) $put['reason'],
        ];
    }

    /**
     * 🚦 #1257 B4 fix 9: why this person cannot send a suggestion NOW — the rule, or the limit of suggestions waiting — asked by the
     * page BEFORE any file is stored, so a refusal leaves nothing behind. `submit()` asks both again under the board's lock.
     *
     * @param array<string,mixed>|null $board
     */
    public static function whyNotSendNow(\mysqli $db, int $userId, int $siteId, ?array $board): string
    {
        $why = self::whyNotPropose($db, $userId, $siteId, $board);
        if ($why !== '' || $board === null) {
            return $why;
        }
        $bw  = NoticeboardBoards::boardWhere('', $board);
        $cnt = $db->prepare(
            "SELECT COUNT(*) AS n FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `suggestedByID` = ? AND `suggestState` = 'waiting'" . $bw['sql']
        );
        $cnt->bind_param('ii' . $bw['types'], $siteId, $userId, ...$bw['params']);
        $cnt->execute();
        $waiting = (int) $cnt->get_result()->fetch_assoc()['n'];
        $cnt->close();

        return $waiting >= self::MAX_WAITING ? self::tooManyWords() : '';
    }

    /** The one sentence for "too many waiting". */
    public static function tooManyWords(): string
    {
        return 'You already have ' . self::MAX_WAITING . ' suggestions waiting on this noticeboard. Wait for a decision, or withdraw one, before sending another.';
    }

    /** Delete a stored file and its private original. Best effort: a missing file is the ordinary case. */
    private static function removeFiles(string $stored): void
    {
        if (preg_match('/^[a-f0-9]{32}\.(png|jpg|gif|webp|mp4|webm)$/', $stored) !== 1) {
            return;
        }
        $path = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard' . DIRECTORY_SEPARATOR . $stored;
        if (is_file($path) === true) {
            @unlink($path);
        }
        $orig = ImageClean::originalPathFor($stored);
        if (is_file($orig) === true) {
            @unlink($orig);
        }
    }

    /** Remove one upload's files and ledger row (a failed submit, a replaced or withdrawn picture). */
    public static function discardUpload(\mysqli $db, int $siteId, string $stored): void
    {
        self::removeFiles($stored);
        $stmt = $db->prepare('DELETE FROM `tblNoticeboardUploads` WHERE `siteID` = ? AND `storedName` = ?');
        $stmt->bind_param('is', $siteId, $stored);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * May this person see a PENDING file? Only the member who made it, and the managers of the board its suggestion is on. A staged
     * file that no suggestion owns yet is the uploader's alone. Asked by `media.php`; never by a public surface.
     */
    public static function mayReadPending(\mysqli $db, int $userId, int $siteId, string $stored): bool
    {
        if ($userId <= 0 || self::ready($db) === false) {
            return false;
        }
        try {
            $stmt = $db->prepare('SELECT `posterID`, `createdByID`, `siteID` FROM `tblNoticeboardUploads` WHERE `storedName` = ? AND `isPending` = 1');
            $stmt->bind_param('s', $stored);
            $stmt->execute();
            $up = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($up === null || (int) $up['siteID'] !== $siteId) {
                return false;
            }
            if ($up['createdByID'] !== null && (int) $up['createdByID'] === $userId) {
                return true;
            }
            if ($up['posterID'] === null) {
                return false;
            }
            $stmt = $db->prepare('SELECT `boardID`, `suggestedByID` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
            $posterId = (int) $up['posterID'];
            $stmt->bind_param('ii', $posterId, $siteId);
            $stmt->execute();
            $poster = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($poster === null) {
                return false;
            }
            if ($poster['suggestedByID'] !== null && (int) $poster['suggestedByID'] === $userId) {
                return true;
            }
            $boardId = $poster['boardID'] === null ? NoticeboardBoards::defaultBoardId($db, $siteId) : (int) $poster['boardID'];
            $board   = $boardId === null ? null : NoticeboardManage::readBoard($db, $siteId, $boardId, false, true);

            return $board !== null && NoticeboardBoards::mayManage($db, $userId, $siteId, $board) === true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // =========================================================================
    // 7️⃣ Suggest, change and send again, withdraw
    // =========================================================================

    /**
     * Save a suggestion: a new one (`$posterId` 0) or a returned one the member changed and sends again.
     * `$file` is a file `acceptFile()` already stored (or null); on any refusal the caller discards it.
     *
     * @param array<string,mixed>      $v      `judgeForm()`'s `values`.
     * @param array<string,mixed>|null $file   `acceptFile()`'s answer.
     * @return array{ok:bool, message:string, status:int, data?:int, replaced?:string}
     *         `replaced` is the stored name of a picture this save took the place of; the caller discards it after the commit.
     */
    public static function submit(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, int $revision, array $v, string $details, string $altText, ?array $file, bool $dropMedia): array
    {
        $db->begin_transaction();
        try {
            $board = NoticeboardManage::readBoard($db, $siteId, $boardId, true);
            $why   = self::whyNotPropose($db, $userId, $siteId, $board);
            if ($why !== '') {
                $db->rollback();

                return ['ok' => false, 'message' => $why, 'status' => $why === 'That noticeboard is not here.' ? 404 : 403];
            }
            $bw = NoticeboardBoards::boardWhere('', $board);

            // How many are already waiting — counted under the board's lock, so two presses at once cannot make six.
            $cnt = $db->prepare(
                "SELECT COUNT(*) AS n FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `suggestedByID` = ? AND `suggestState` = 'waiting'" . $bw['sql']
            );
            $cnt->bind_param('ii' . $bw['types'], $siteId, $userId, ...$bw['params']);
            $cnt->execute();
            $waiting = (int) $cnt->get_result()->fetch_assoc()['n'];
            $cnt->close();
            if ($waiting >= self::MAX_WAITING) {
                $db->rollback();

                return ['ok' => false, 'message' => self::tooManyWords(), 'status' => 422];
            }

            $replaced = '';
            $image    = (string) $v['image'];
            $thumb    = (string) $v['thumb'];
            $mediaTyp = (string) $v['mediaType'];
            if ($file !== null) {
                $image    = Site::url('noticeboard/media') . '?f=' . rawurlencode((string) $file['storedName']);
                $thumb    = '';
                $mediaTyp = (string) $file['mediaType'];
            }

            if ($posterId > 0) {
                $sel = $db->prepare(
                    'SELECT `revision`, `mediaUrl`, `thumbUrl`, `mediaType`, `suggestState` FROM `tblNoticeboardPosters` '
                    . 'WHERE `posterID` = ? AND `siteID` = ? AND `suggestedByID` = ? AND `isDeleted` = 0 AND `suggestState` IS NOT NULL' . $bw['sql'] . ' FOR UPDATE'
                );
                $sel->bind_param('iii' . $bw['types'], $posterId, $siteId, $userId, ...$bw['params']);
                $sel->execute();
                $row = $sel->get_result()->fetch_assoc();
                $sel->close();
                if ($row === null) {
                    $db->rollback();

                    return ['ok' => false, 'message' => 'That suggestion is not here any more.', 'status' => 404];
                }
                if ((string) $row['suggestState'] !== self::STATE_RETURNED) {
                    $db->rollback();

                    return ['ok' => false, 'message' => 'That suggestion is waiting for a decision, so it cannot be changed. You can withdraw it and send a new one.', 'status' => 422];
                }
                if ((int) $row['revision'] !== $revision) {
                    $db->rollback();

                    return ['ok' => false, 'message' => 'That suggestion changed since you opened it. Open it again.', 'status' => 409];
                }
                // Neither a new file nor a typed link nor "remove it": the picture stays exactly as it was.
                if ($file === null && $v['image'] === '' && $dropMedia === false) {
                    $image    = (string) $row['mediaUrl'];
                    $thumb    = (string) $row['thumbUrl'];
                    $mediaTyp = (string) $row['mediaType'];
                } elseif ($file === null && $v['image'] === '') {
                    $image = '';
                    $thumb = '';
                    $mediaTyp = 'text';
                }
                $oldStored = NoticeboardMedia::extractStoredName((string) $row['mediaUrl']);
                if ($oldStored !== null && $image !== (string) $row['mediaUrl']) {
                    $replaced = $oldStored;
                }
                $up = $db->prepare(
                    'UPDATE `tblNoticeboardPosters` SET `title` = ?, `kicker` = ?, `category` = ?, `scheduleType` = ?, `eventDate` = ?, `weekday` = ?, `eventTime` = ?, '
                    . '`endTime` = NULL, `isAllDay` = 0, `scheduleRule` = NULL, `location` = ?, `link` = ?, `mediaType` = ?, `mediaUrl` = ?, `canvaUrl` = \'\', `thumbUrl` = ?, '
                    . '`details` = ?, `altText` = ?, `suggestState` = \'waiting\', `suggestNote` = NULL, `suggestMailedAt` = NULL, `updatedByID` = ?, `revision` = `revision` + 1 '
                    . 'WHERE `posterID` = ? AND `siteID` = ? AND `suggestedByID` = ? AND `revision` = ?'
                );
                $up->bind_param(
                    'sssssissssssssiiiii',
                    $v['title'], $v['kicker'], $v['category'], $v['schedule'], $v['date'], $v['weekday'], $v['time'],
                    $v['location'], $v['link'], $mediaTyp, $image, $thumb, $details, $altText, $userId,
                    $posterId, $siteId, $userId, $revision
                );
                $up->execute();
                $done = $up->affected_rows;
                $up->close();
                if ($done !== 1) {
                    $db->rollback();

                    return ['ok' => false, 'message' => 'That suggestion changed since you opened it. Open it again.', 'status' => 409];
                }
                $saved = $posterId;
            } else {
                $ins = $db->prepare(
                    'INSERT INTO `tblNoticeboardPosters` (`siteID`, `title`, `kicker`, `category`, `scheduleType`, `eventDate`, `weekday`, `eventTime`, `location`, `link`, '
                    . '`mediaType`, `mediaUrl`, `canvaUrl`, `thumbUrl`, `colorIndex`, `aspect`, `useSerif`, `showOverlay`, `sortOrder`, `createdByID`, `updatedByID`, `boardID`, '
                    . '`isDraft`, `details`, `altText`, `suggestedByID`, `suggestState`) '
                    . "VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?, 0, '4/5', 0, 0, 0, ?, ?, ?, 1, ?, ?, ?, 'waiting')"
                );
                $ins->bind_param(
                    'isssssissssssiiissi',
                    $siteId, $v['title'], $v['kicker'], $v['category'], $v['schedule'], $v['date'], $v['weekday'], $v['time'], $v['location'], $v['link'],
                    $mediaTyp, $image, $thumb, $userId, $userId, $boardId, $details, $altText, $userId
                );
                $ins->execute();
                $saved = (int) $db->insert_id;
                $ins->close();
            }

            if ($file !== null) {
                $link = $db->prepare('UPDATE `tblNoticeboardUploads` SET `posterID` = ?, `isPending` = 1 WHERE `siteID` = ? AND `storedName` = ? AND `createdByID` = ? AND `posterID` IS NULL');
                $stored = (string) $file['storedName'];
                $link->bind_param('iisi', $saved, $siteId, $stored, $userId);
                $link->execute();
                $link->close();
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        Logger::activity('NoticeboardSuggestionSent', 'Notice #' . $saved . ' suggested for board #' . $boardId . '.', $userId);
        $out = ['ok' => true, 'message' => $posterId > 0 ? 'Your suggestion was sent again.' : 'Thank you. Your suggestion was sent to the noticeboard\'s managers.', 'status' => 200, 'data' => $saved];
        if ($replaced !== '') {
            $out['replaced'] = $replaced;
        }

        return $out;
    }

    /**
     * Withdraw one of the member's own unfinished suggestions: the row and its private files go. Only the member's own, only while
     * waiting or sent back (an approved notice is the organisation's).
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function withdraw(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId): array
    {
        $files = [];
        $db->begin_transaction();
        try {
            $board = NoticeboardManage::readBoard($db, $siteId, $boardId, true, true);
            if ($board === null || $userId <= 0) {
                $db->rollback();

                return ['ok' => false, 'message' => 'That noticeboard is not here.', 'status' => 404];
            }
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $sel = $db->prepare(
                'SELECT `posterID` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `suggestedByID` = ? AND `suggestState` IS NOT NULL AND `isDeleted` = 0'
                . $bw['sql'] . ' FOR UPDATE'
            );
            $sel->bind_param('iii' . $bw['types'], $posterId, $siteId, $userId, ...$bw['params']);
            $sel->execute();
            $row = $sel->get_result()->fetch_assoc();
            $sel->close();
            if ($row === null) {
                $db->rollback();

                return ['ok' => false, 'message' => 'That suggestion is not here any more.', 'status' => 404];
            }
            $files = self::uploadNamesOf($db, $siteId, [$posterId]);
            $del   = $db->prepare('DELETE FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `suggestedByID` = ? AND `suggestState` IS NOT NULL');
            $del->bind_param('iii', $posterId, $siteId, $userId);
            $del->execute();
            $del->close();
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }
        foreach ($files as $stored) {
            self::discardUpload($db, $siteId, $stored);
        }
        Logger::activity('NoticeboardSuggestionWithdrawn', 'Suggestion #' . $posterId . ' withdrawn from board #' . $boardId . '.', $userId);

        return ['ok' => true, 'message' => 'Your suggestion was withdrawn.', 'status' => 200];
    }

    /**
     * Erasure (D-282): delete every UNFINISHED suggestion (waiting or sent back) these accounts made, with its pictures, its private
     * originals and its ledger rows, plus any pending file they staged that no suggestion owns. Approved notices are the organisation's and
     * only lose the account number (the catalogue's `unlink`). THROWS with fixed words on a failed read or delete, so a request cannot close
     * as completed over a suggestion that is still there.
     *
     * @param list<int> $userIds
     * @return int How many suggestions were deleted.
     */
    public static function eraseUnfinishedOf(\mysqli $db, array $userIds): int
    {
        if (self::ready($db) === false) {
            return 0;
        }
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return 0;
        }
        try {
            $marks = implode(',', array_fill(0, count($userIds), '?'));
            $types = str_repeat('i', count($userIds));
            $sel   = $db->prepare('SELECT `posterID`, `siteID` FROM `tblNoticeboardPosters` WHERE `suggestedByID` IN (' . $marks . ') AND `suggestState` IS NOT NULL');
            $sel->bind_param($types, ...$userIds);
            $sel->execute();
            $rows = $sel->get_result()->fetch_all(MYSQLI_ASSOC);
            $sel->close();
            $stray = $db->prepare('SELECT `storedName`, `siteID` FROM `tblNoticeboardUploads` WHERE `createdByID` IN (' . $marks . ') AND `isPending` = 1 AND `posterID` IS NULL');
            $stray->bind_param($types, ...$userIds);
            $stray->execute();
            $strays = $stray->get_result()->fetch_all(MYSQLI_ASSOC);
            $stray->close();
            foreach ($rows as $r) {
                $site  = (int) $r['siteID'];
                $files = self::uploadNamesOf($db, $site, [(int) $r['posterID']]);
                $del   = $db->prepare('DELETE FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ?');
                $pid   = (int) $r['posterID'];
                $del->bind_param('ii', $pid, $site);
                $del->execute();
                $del->close();
                foreach ($files as $stored) {
                    self::discardUpload($db, $site, $stored);
                }
            }
            foreach ($strays as $r) {
                self::discardUpload($db, (int) $r['siteID'], (string) $r['storedName']);
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('the notices this person suggested but nobody had approved yet could not all be deleted');
        }

        return count($rows);
    }

    /** @param list<int> $posterIds @return list<string> Stored names of the uploads these notices own. */
    private static function uploadNamesOf(\mysqli $db, int $siteId, array $posterIds): array
    {
        if ($posterIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($posterIds), '?'));
        $stmt  = $db->prepare('SELECT `storedName` FROM `tblNoticeboardUploads` WHERE `siteID` = ? AND `posterID` IN (' . $marks . ')');
        $stmt->bind_param('i' . str_repeat('i', count($posterIds)), $siteId, ...$posterIds);
        $stmt->execute();
        $names = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'storedName');
        $stmt->close();

        return array_map('strval', $names);
    }

    // =========================================================================
    // 8️⃣ A manager decides
    // =========================================================================

    /**
     * Approve a waiting suggestion: it becomes a live notice at the end of the board, its picture stops being private, and the suggestion
     * marks are cleared. The manager's right is asked again under the board's lock.
     *
     * 📍 B6 (D-283): a video FILE is stored as sent, so a place it was filmed goes public with the approval. When the file holds one,
     * the approval is refused unless `$locationAccepted` is true (the manager ticked "I understand the filming location will be
     * public"). It is judged HERE, under the lock, from the file as it is now: the page's box is a courtesy, this is the rule (#647).
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function approve(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, int $revision, bool $locationAccepted = false): array
    {
        $out = NoticeboardManage::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $userId, $siteId, $posterId, $revision, $locationAccepted): array {
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $row = self::lockSuggestion($db, $siteId, $bw, $posterId);
            if ($row === null) {
                return ['ok' => false, 'message' => 'That suggestion is not on this board any more.'];
            }
            if ((string) $row['suggestState'] !== self::STATE_WAITING) {
                return ['ok' => false, 'message' => 'That suggestion was sent back to the member, so it cannot be approved until they send it again.'];
            }
            if ((int) $row['revision'] !== $revision) {
                return ['ok' => false, 'message' => 'The member changed that suggestion since you opened this page. Open the list again.'];
            }
            if ($locationAccepted === false) {
                $hid = self::hiddenDetailsOf($row);
                if ($hid['hasLocation'] === true) {
                    return ['ok' => false, 'message' => 'This video holds the place it was filmed. Tick "I understand the filming location will be public" to approve it, or send it back.'];
                }
                if ($hid['needsTick'] === true) {
                    // 📍 A video whose details could not be fully read cannot be ruled out as holding a place: same tick, plain words.
                    return ['ok' => false, 'message' => 'This video could not be fully read, so it may hold a filming location. Approving makes whatever it holds public. Tick "I understand what this video holds will be public" to approve it, or send it back.'];
                }
            }
            $next = $db->prepare('SELECT COALESCE(MAX(`sortOrder`), 0) + 1 AS `n` FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0' . $bw['sql']);
            $next->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
            $next->execute();
            $order = (int) $next->get_result()->fetch_assoc()['n'];
            $next->close();
            $up = $db->prepare(
                'UPDATE `tblNoticeboardPosters` SET `isDraft` = 0, `suggestState` = NULL, `suggestNote` = NULL, `sortOrder` = ?, `alertedAt` = NULL, `pushedAt` = NULL, '
                . '`updatedByID` = ?, `revision` = `revision` + 1 WHERE `posterID` = ? AND `siteID` = ? AND `suggestState` = \'waiting\' AND `revision` = ?'
            );
            $up->bind_param('iiiii', $order, $userId, $posterId, $siteId, $revision);
            $up->execute();
            $done = $up->affected_rows;
            $up->close();
            if ($done !== 1) {
                return ['ok' => false, 'message' => 'That suggestion changed meanwhile. Open the list again.'];
            }
            $pic = $db->prepare('UPDATE `tblNoticeboardUploads` SET `isPending` = 0 WHERE `siteID` = ? AND `posterID` = ?');
            $pic->bind_param('ii', $siteId, $posterId);
            $pic->execute();
            $pic->close();

            return ['ok' => true, 'message' => 'The notice is now on the noticeboard.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardSuggestionApproved', 'Suggestion #' . $posterId . ' approved on board #' . $boardId . '.', $userId);
        }

        return $out;
    }

    /**
     * Send a waiting suggestion back to the member with the manager's note. It stays a private draft; the member changes it and sends it again.
     *
     * @return array{ok:bool, message:string, status:int}
     */
    public static function returnToMember(\mysqli $db, int $userId, int $siteId, int $boardId, int $posterId, int $revision, mixed $rawNote): array
    {
        $note = NoticeboardManage::cleanWord($rawNote, self::MAX_NOTE);
        if ($note === null) {
            return ['ok' => false, 'message' => 'Write a short note to the member saying what to change (at most ' . self::MAX_NOTE . ' characters, on one line).', 'status' => 422];
        }
        $out = NoticeboardManage::inBoard($db, $userId, $siteId, $boardId, 'notices', function (array $board) use ($db, $userId, $siteId, $posterId, $revision, $note): array {
            $bw  = NoticeboardBoards::boardWhere('', $board);
            $row = self::lockSuggestion($db, $siteId, $bw, $posterId);
            if ($row === null) {
                return ['ok' => false, 'message' => 'That suggestion is not on this board any more.'];
            }
            if ((string) $row['suggestState'] !== self::STATE_WAITING) {
                return ['ok' => false, 'message' => 'That suggestion has already been sent back.'];
            }
            if ((int) $row['revision'] !== $revision) {
                return ['ok' => false, 'message' => 'The member changed that suggestion since you opened this page. Open the list again.'];
            }
            $up = $db->prepare(
                'UPDATE `tblNoticeboardPosters` SET `suggestState` = \'returned\', `suggestNote` = ?, `updatedByID` = ?, `revision` = `revision` + 1 '
                . 'WHERE `posterID` = ? AND `siteID` = ? AND `suggestState` = \'waiting\' AND `revision` = ?'
            );
            $up->bind_param('siiii', $note, $userId, $posterId, $siteId, $revision);
            $up->execute();
            $done = $up->affected_rows;
            $up->close();

            return $done === 1 ? ['ok' => true, 'message' => 'The suggestion was sent back to the member with your note.'] : ['ok' => false, 'message' => 'That suggestion changed meanwhile. Open the list again.'];
        });
        if ($out['ok'] === true) {
            Logger::activity('NoticeboardSuggestionReturned', 'Suggestion #' . $posterId . ' sent back on board #' . $boardId . '.', $userId);
        }

        return $out;
    }

    /**
     * One suggestion of this board, read under a lock.
     *
     * @param array{sql:string, types:string, params:list<mixed>} $bw `boardWhere()`
     * @return array<string,mixed>|null
     */
    private static function lockSuggestion(\mysqli $db, int $siteId, array $bw, int $posterId): ?array
    {
        $stmt = $db->prepare(
            'SELECT `posterID`, `revision`, `suggestState`, `suggestedByID`, `mediaType`, `mediaUrl` FROM `tblNoticeboardPosters` '
            . 'WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `suggestState` IS NOT NULL' . $bw['sql'] . ' FOR UPDATE'
        );
        $stmt->bind_param('ii' . $bw['types'], $posterId, $siteId, ...$bw['params']);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row;
    }

    /**
     * 📍 B6: what the VIDEO FILE of a suggestion says about where and when it was filmed, read from the private copy when asked (nothing
     * is stored, so nothing needs erasing and nothing can go stale). A picture, a link or a missing file gives `isVideoFile` false or
     * `readable` false. Never throws.
     *
     * @param array<string,mixed> $row A suggestion row holding `mediaType` and `mediaUrl`.
     * `needsTick` is true when the manager must tick before approving: a place was FOUND (`hasLocation`), or the file could not be
     * fully read (`readable` false: too large a header, cut short, not an MP4/MOV, missing), because then a place cannot be ruled out.
     * A picture, a link, and a video read in full with no place need none.
     *
     * @return array{isVideoFile:bool, hasLocation:bool, needsTick:bool, meta:array<string,mixed>|null, stored:string}
     */
    public static function hiddenDetailsOf(array $row): array
    {
        $none = ['isVideoFile' => false, 'hasLocation' => false, 'needsTick' => false, 'meta' => null, 'stored' => ''];
        if ((string) ($row['mediaType'] ?? '') !== 'video') {
            return $none;
        }
        $stored = NoticeboardMedia::extractStoredName((string) ($row['mediaUrl'] ?? ''));
        if ($stored === null) {
            return $none;   // a YouTube or Vimeo link: nothing of ours to read
        }
        $meta = VideoMetadata::read(PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard' . DIRECTORY_SEPARATOR . $stored);

        return [
            'isVideoFile' => true, 'hasLocation' => $meta['hasLocation'] === true,
            'needsTick'   => $meta['hasLocation'] === true || $meta['readable'] !== true,
            'meta'        => $meta, 'stored' => $stored,
        ];
    }

    // =========================================================================
    // 9️⃣ Telling the managers
    // =========================================================================

    /**
     * E-mail the managers of a board that a suggestion is waiting. The mark `suggestMailedAt` is written BEFORE anything is sent, on purpose
     * (leans to "never twice"): if the mail service then fails, that suggestion's e-mail is not retried — managers still see it
     * waiting on the Suggestions page. ONCE per submission: the claim is one conditional UPDATE on
     * `suggestMailedAt`, so two presses cannot send it twice and sending it again after a return sends a fresh one. The message names
     * no member and holds nothing the member typed. NEVER THROWS: the suggest page must not fail because of a mail fault.
     *
     * @return int How many e-mails were handed to the mail service.
     */
    public static function notifyManagers(\mysqli $db, int $siteId, int $boardId, int $posterId): int
    {
        try {
            $claim = $db->prepare('UPDATE `tblNoticeboardPosters` SET `suggestMailedAt` = UTC_TIMESTAMP() WHERE `posterID` = ? AND `siteID` = ? AND `suggestState` = \'waiting\' AND `suggestMailedAt` IS NULL');
            $claim->bind_param('ii', $posterId, $siteId);
            $claim->execute();
            $claimed = $claim->affected_rows;
            $claim->close();
            if ($claimed !== 1) {
                return 0;
            }
            $board = NoticeboardManage::readBoard($db, $siteId, $boardId, false);
            if ($board === null) {
                return 0;
            }
            $to = self::managerAddresses($db, $siteId, $boardId);
            if ($to === []) {
                return 0;
            }
            $waiting = self::waitingOn($db, $siteId, $board);
            $link    = PortalAddress::absolute('noticeboard/manage/suggestions?board=' . $boardId, $siteId);
            $body    = 'A member has suggested a notice for the noticeboard "' . (string) $board['name'] . '". '
                . ($waiting === 1 ? '1 suggestion is' : $waiting . ' suggestions are') . ' waiting for a decision.' . "\n\n"
                . ($link !== '' ? 'Approve it or send it back with a note: ' . $link : 'Open Approvals in the portal to approve it or send it back with a note.');
            $sent = 0;
            foreach ($to as $address) {
                Mailer::send($address, 'A noticeboard suggestion is waiting', $body, [], ['bodyIsText' => true, 'siteId' => $siteId]);
                $sent++;
            }

            return $sent;
        } catch (\Throwable $e) {
            error_log('Noticeboard suggestions: the e-mail to managers stopped: ' . get_class($e));

            return 0;
        }
    }

    /**
     * Who is told: the people named as managers of this board (account and membership switched on); where none is named, the
     * organisation's administrators, so a waiting suggestion is never unannounced.
     *
     * @return list<string> E-mail addresses.
     */
    public static function managerAddresses(\mysqli $db, int $siteId, int $boardId): array
    {
        $stmt = $db->prepare(
            'SELECT DISTINCT u.`emailAddress` FROM `tblNoticeboardManagers` m '
            . 'JOIN `tblUsers` u ON u.`userID` = m.`userID` JOIN `tblUserSites` us ON us.`userID` = m.`userID` AND us.`siteID` = m.`siteID` '
            . 'WHERE m.`boardID` = ? AND m.`siteID` = ? AND u.`isActive` = 1 AND us.`isActive` = 1'
        );
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $out = [];
        foreach ($rows as $r) {
            $a = trim((string) $r['emailAddress']);
            if (filter_var($a, FILTER_VALIDATE_EMAIL) !== false) {
                $out[strtolower($a)] = $a;
            }
        }
        if ($out === []) {
            foreach (ImportNotifier::recipients($db, $siteId) as $p) {
                if (filter_var($p['email'], FILTER_VALIDATE_EMAIL) !== false) {
                    $out[strtolower($p['email'])] = $p['email'];
                }
            }
        }

        return array_values($out);
    }
}
