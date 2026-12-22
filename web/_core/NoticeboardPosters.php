<?php
// Path: _core/NoticeboardPosters.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — one poster's fields, judged and shaped (#1162)
 * -----------------------------------------------------------------------------
 * The ONE place a poster sent to the noticeboard's save address is checked, and
 * the ONE place a stored row becomes the JSON the board reads. Both
 * `api/noticeboard/list` and `api/noticeboard/save` use it, so the notice a
 * save hands back and the notice the next load shows cannot differ.
 *
 * WHY THE CHECKS REFUSE RATHER THAN CLEAN UP. The handler used to cut, default
 * or skip whatever it did not like and answer "saved", so a person could type a
 * notice, press Pin, be told nothing was wrong, and find it gone after a reload.
 * Every refusal here names the field in ordinary words, because the message is
 * shown to the person on the board, above the button they pressed.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1162
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardPosters
{
    /** The nine filter words the board's own editor offers. */
    public const CATEGORIES = [
        'Music', 'Market', 'Workshop', 'Community', 'Family', 'Sport', 'Arts', 'Fundraiser', 'Other',
    ];

    /** The five shapes the editor's Shape list offers. */
    public const ASPECTS = ['4/5', '3/4', '5/7', '1/1', '4/3'];

    /** The longest picture description and details a notice may hold (the same figures a member's suggestion has). */
    public const MAX_ALT     = 255;
    public const MAX_DETAILS = 2000;

    /** The columns a poster's JSON is built from, for a SELECT. */
    public const COLUMNS = '`posterID`, `title`, `kicker`, `category`, `scheduleType`, `eventDate`, `weekday`, '
        . '`eventTime`, `location`, `link`, `mediaType`, `mediaUrl`, `canvaUrl`, `thumbUrl`, '
        . '`colorIndex`, `aspect`, `useSerif`, `showOverlay`, `revision`';

    /**
     * The columns that exist only once migration 496 has run: the board, the
     * fallback and draft marks, the show-from and show-until days, and the
     * schedule (#1257). A poster's JSON carries the schedule words from them.
     */
    public const SCHEDULE_COLUMNS = '`boardID`, `isDraft`, `isFallback`, `showFrom`, `showUntil`, `endTime`, `isAllDay`, `scheduleRule`, `isPinned`, `sortOrder`, `eventID`, `isEventCard`';

    /** The picture's spoken description and the longer details (#1257 B1); they exist from the same migration as the schedule. */
    public const TEXT_COLUMNS = '`altText`, `details`';

    /**
     * The columns to SELECT: the old ones, plus the new ones once the storage
     * is there (files reach a server before anybody presses "Run migrations").
     */
    public static function columnsFor(\mysqli $db): string
    {
        return NoticeboardBoards::ready($db) === true ? self::COLUMNS . ', ' . self::SCHEDULE_COLUMNS . ', ' . self::TEXT_COLUMNS : self::COLUMNS;
    }

    /**
     * A database row in the shape the board reads.
     *
     * @param array<string, mixed> $row  A row holding the COLUMNS above (and, after migration 496, the SCHEDULE_COLUMNS).
     * @param string|null          $zone The organisation's time zone; with it the notice's words, next date and
     *                                   "ended" mark are worked out by NoticeboardSchedule (#1257).
     * @return array<string, mixed>
     */
    public static function shape(array $row, ?string $zone = null): array
    {
        // 🎬 A stored YouTube/Vimeo link is handed to the board as an embedded player with a picture:
        //    the board already draws that for a Canva design (a picture on the card, a frame when the
        //    notice is opened). judge() turns it back into a video notice when the board saves it.
        $video = $row['mediaType'] === 'video' ? NoticeboardVideo::parse((string) $row['mediaUrl']) : null;

        // ⏰ #1257: the schedule's words come from the server so the board, the foyer and the public
        //    door all say the same thing; the board uses them when present (hand-edit 22).
        $extra = [];
        if ($zone !== null && array_key_exists('scheduleRule', $row) === true) {
            $st = NoticeboardSchedule::state($row, $zone);
            $extra = [
                'whenLabel' => NoticeboardSchedule::whenLabel($row, $zone, ' · '),
                'nextAt'    => $st['nextAt'],
                // 🗓️ #1257 (B3, item 22): 'today', 'week' or '' on the ORGANISATION's calendar, for the board's chips and badges.
                'dayWord'   => NoticeboardSchedule::dayWord($st, $zone),
                'ended'     => $st['ended'],
                'fallback'  => (int) ($row['isFallback'] ?? 0) === 1,
                // 📌 #1257 P3: a pinned notice is listed first, in the order its managers chose (hand-edit 25).
                'pinned'    => (int) ($row['isPinned'] ?? 0) === 1,
                'order'     => (int) ($row['sortOrder'] ?? 0),
                'draft'     => (int) ($row['isDraft'] ?? 0) === 1,
                'endTime'   => $row['endTime'] !== null ? substr((string) $row['endTime'], 0, 5) : '',
                'allDay'    => (int) ($row['isAllDay'] ?? 0) === 1,
                'pattern'   => NoticeboardSchedule::patternWords($row),
                // 📅 #1257 PE: a notice built from an event takes its title, day, time and place from it; the board may not edit those.
                'eventLinked' => ($row['eventID'] ?? null) !== null,
                // 📅 #1257 PE: true when the picture is a card made from the event's own details (the event had no picture or video).
                'eventCard'   => (int) ($row['isEventCard'] ?? 0) === 1,
            ];
        }

        // 📝 #1257 (B1): handed back only when the row carries them, always as plain text the board must escape.
        if (array_key_exists('altText', $row) === true) {
            $extra['altText'] = (string) ($row['altText'] ?? '');
            $extra['details'] = (string) ($row['details'] ?? '');
        }

        return $extra + [
            'id'         => 'p' . (int) $row['posterID'],
            'revision'   => (int) $row['revision'],
            'title'      => $row['title'],
            'kicker'     => $row['kicker'],
            'category'   => $row['category'],
            'schedule'   => $row['scheduleType'],
            'date'       => $row['eventDate'] ?? '',
            'weekday'    => $row['weekday'] !== null ? (int) $row['weekday'] : null,
            'time'       => $row['eventTime'] !== null ? substr((string) $row['eventTime'], 0, 5) : '',
            'location'   => $row['location'],
            'link'       => $row['link'],
            'mediaType'  => $video !== null ? 'canva' : ($row['mediaType'] === 'text' ? 'image' : $row['mediaType']),
            'image'      => $video !== null ? '' : $row['mediaUrl'],
            'canva'      => $video !== null ? NoticeboardVideo::embedUrl($video) : $row['canvaUrl'],
            // Both read by the board only for a video link (hand-edit 19): the company's name for the
            // card's badge and button, and the video's own page for "Watch on ...".
            'videoSite'  => $video === null ? '' : ($video['provider'] === 'youtube' ? 'YouTube' : 'Vimeo'),
            'videoUrl'   => $video === null ? '' : NoticeboardVideo::canonicalUrl($video),
            'thumb'      => $row['thumbUrl'],
            'colorIndex' => (int) $row['colorIndex'],
            'aspect'     => $row['aspect'],
            'serif'      => (int) $row['useSerif'] === 1,
            'overlay'    => (int) $row['showOverlay'] === 1,
        ];
    }

    /**
     * Judge one posted poster.
     *
     * @param array<mixed>      $p          The `poster` object from the request body.
     * @param list<string>|null $categories The words the notice's board offers (D-268), or null for the nine this board has always offered.
     * @return array{error: string}|array{values: array<string, mixed>, needsVimeoPicture: bool, notes: list<string>}
     */
    public static function judge(array $p, ?array $categories = null): array
    {
        $text = static function (string $key) use ($p): ?string {
            $v = $p[$key] ?? '';
            if ($v === null) {
                return '';
            }
            return is_string($v) === true ? trim($v) : null;
        };

        $title = $text('title');
        if ($title === null || $title === '') {
            return ['error' => 'Give the notice a title.'];
        }
        if (mb_strlen($title) > 255) {
            return ['error' => 'The title is too long: at most 255 characters.'];
        }

        $kicker = $text('kicker');
        if ($kicker === null) {
            return ['error' => 'The sub-label must be text.'];
        }
        if (mb_strlen($kicker) > 120) {
            return ['error' => 'The sub-label is too long: at most 120 characters.'];
        }

        $location = $text('location');
        if ($location === null) {
            return ['error' => 'The location must be text.'];
        }
        if (mb_strlen($location) > 255) {
            return ['error' => 'The location is too long: at most 255 characters.'];
        }

        $category = $text('category');
        $offered = $categories ?? self::CATEGORIES;
        if ($category === '') {
            // No word chosen: "Other", or the board's first word where it has no "Other".
            $category = in_array('Other', $offered, true) === true ? 'Other' : $offered[0];
        }
        if ($category === null || in_array($category, $offered, true) === false) {
            return ['error' => 'Choose a category from the list: ' . implode(', ', $offered) . '.'];
        }

        $schedule = $text('schedule');
        if ($schedule === '') {
            $schedule = 'once';
        }
        // A repeat or a run of days is set on the schedule page; the board sends the word back unchanged
        // when somebody edits only the title, and the save then leaves the stored schedule exactly alone.
        $keepSchedule = $schedule === 'rule' || $schedule === 'range';
        if ($schedule !== 'once' && $schedule !== 'weekly' && $keepSchedule === false) {
            return ['error' => 'Choose either a one-off date or a weekly day.'];
        }

        // A date is checked as TEXT and with checkdate(), and stored as written.
        // Never strtotime(): that rolls 31 February into March (#777).
        $date = null;
        if ($schedule === 'once') {
            $raw = $text('date');
            if ($raw === null) {
                return ['error' => 'The date is not a real date.'];
            }
            if ($raw !== '') {
                if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) !== 1
                    || (int) $m[1] < 1000
                    || checkdate((int) $m[2], (int) $m[3], (int) $m[1]) === false
                ) {
                    return ['error' => 'The date is not a real date.'];
                }
                $date = $raw;
            }
        }

        $weekday = null;
        if ($schedule === 'weekly') {
            $raw = $p['weekday'] ?? null;
            if (is_string($raw) === true && preg_match('/^[0-6]$/', $raw) === 1) {
                $raw = (int) $raw;
            }
            if (is_int($raw) === false || $raw < 0 || $raw > 6) {
                return ['error' => 'Choose the day of the week the notice repeats on.'];
            }
            $weekday = $raw;
        }

        // A time written on a form is a reading on a clock: kept as text.
        $time = null;
        $raw  = $text('time');
        if ($raw === null || ($raw !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $raw) !== 1)) {
            return ['error' => 'The time must be hours and minutes on the 24-hour clock, such as 19:30.'];
        }
        if ($raw !== '' && $keepSchedule === false) {
            $time = $raw . ':00';
        }

        $link = $text('link');
        if ($link === null) {
            return ['error' => 'The link must be a web address starting with https://.'];
        }
        if ($link !== '' && preg_match('#^https?://[^/\s]+\S*$#i', $link) !== 1) {
            if (preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)+(/\S*)?$#i', $link) === 1) {
                $link = 'https://' . $link;
            } else {
                return ['error' => 'The link must be a web address starting with https://.'];
            }
        }
        // 🔒 #1257 (B1): the public pages and the website script only ever follow an https:// address, so a plain
        //    http:// link would silently stop working there. It is upgraded, and the manager is TOLD (in `notes`,
        //    which the save answers with as a list of plain-words sentences) so they can check the other site really answers over https.
        $notes = [];
        if (preg_match('#^http://#i', $link) === 1) {
            $link    = 'https://' . substr($link, 7);
            $notes[] = 'The link started with http://, which visitors\' browsers may refuse to follow from the public pages, so it was changed to https://. '
                . 'Open it once to check that the other website really answers there.';
        }
        // The length is judged AFTER the upgrade: https:// is one character longer than http://, and the column
        // holds 1024 characters, so a link that fitted as typed must not be refused by the database as stored.
        if (mb_strlen($link) > 1024) {
            return ['error' => 'The link is too long: at most 1024 characters.'];
        }

        // 📝 #1257 (B1, items 24 and 25): the picture's spoken description and the longer details. Both are plain
        //    TEXT, never HTML; every surface escapes them. Judged only when the post carries them, so a save from
        //    a form that does not know them leaves what is stored alone (the caller sees no key).
        $extra = [];
        foreach (['altText' => ['description of the picture', self::MAX_ALT], 'details' => ['details', self::MAX_DETAILS]] as $key => [$what, $max]) {
            if (array_key_exists($key, $p) === false) {
                continue;
            }
            $v = $p[$key] === null ? '' : $p[$key];
            if (is_string($v) === false || preg_match('//u', $v) !== 1 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v) === 1) {
                return ['error' => 'The ' . $what . ' could not be read as text. Please retype it.'];
            }
            $v = trim(str_replace(["\r\n", "\r"], "\n", $v));
            if (mb_strlen($v) > $max) {
                return ['error' => 'The ' . $what . ' is too long: at most ' . $max . ' characters.'];
            }
            $extra[$key] = $v;
        }

        // The shape: the editor's own five, or the ratio a Canva embed code
        // gives (the board works that out as a number with four decimals).
        $aspect = $text('aspect');
        if ($aspect === '') {
            $aspect = '4/5';
        }
        if ($aspect === null
            || (in_array($aspect, self::ASPECTS, true) === false && preg_match('/^\d{1,3}\.\d{1,4}$/', $aspect) !== 1)
        ) {
            return ['error' => 'Choose a shape from the list.'];
        }

        $colorIndex = $p['colorIndex'] ?? 0;
        if (is_string($colorIndex) === true && preg_match('/^[0-7]$/', $colorIndex) === 1) {
            $colorIndex = (int) $colorIndex;
        }
        if (is_int($colorIndex) === false || $colorIndex < 0 || $colorIndex > 7) {
            return ['error' => 'Choose one of the eight colours.'];
        }

        $image = $text('image');
        $canva = $text('canva');
        $thumb = $text('thumb');
        if ($image === null || $canva === null || $thumb === null) {
            return ['error' => 'The picture, video or Canva address must be text.'];
        }
        if (str_starts_with($image, 'data:') === true) {
            return ['error' => 'Upload files via the media library; data: URIs are not accepted here'];
        }

        // 🛡️ Scheme allowlist for media — http(s) absolute or root-relative only
        //    (LivePrompt ctaUrl precedent, PR #358). Anything else is stored as
        //    empty, as it always has been.
        $safeUrl = static function (string $u): string {
            return preg_match('#^(https?://|/)#i', $u) === 1 ? $u : '';
        };
        $image = $safeUrl($image);
        $thumb = $safeUrl($thumb);
        // 🎬 A YouTube or Vimeo link (D-271). It may arrive as the picture/video address (a manager
        //    pasting a link) or as the player address the board gets back from shape() (so editing
        //    only the title keeps working). Either way what is STORED is the one canonical watch
        //    address and a picture address; the canva column is never used for it.
        $video = NoticeboardVideo::parse($image) ?? NoticeboardVideo::parse($canva);
        $needsVimeoPicture = false;
        if ($video !== null) {
            $image = NoticeboardVideo::canonicalUrl($video);
            $canva = '';
            if ($thumb === '' || NoticeboardVideo::isOwnThumbnail($thumb) === true) {
                // Ours to recompute for THIS link. A picture the manager typed themselves is kept.
                $own   = NoticeboardVideo::thumbnailUrl($video);
                $thumb = $own ?? '';
                $needsVimeoPicture = $own === null;
            }
        }
        if ($video === null && $canva !== '' && preg_match('#^https://www\.canva\.com/#i', $canva) !== 1) {
            $canva = '';
        }
        foreach (['picture or video address' => $image, 'Canva address' => $canva, 'thumbnail address' => $thumb] as $what => $v) {
            if (mb_strlen($v) > 1024) {
                return ['error' => 'The ' . $what . ' is too long: at most 1024 characters.'];
            }
        }

        // mediaType follows what is actually there; the client's word only
        // decides between a picture and a video.
        $mediaType = ($p['mediaType'] ?? 'image') === 'video' ? 'video' : 'image';
        if ($video !== null) {
            $mediaType = 'video';
        } elseif ($canva !== '') {
            $mediaType = 'canva';
        } elseif ($image === '') {
            $mediaType = 'text';
        }

        return ['needsVimeoPicture' => $needsVimeoPicture, 'notes' => $notes, 'values' => $extra + [
            'keepSchedule' => $keepSchedule,
            'title'      => $title,
            'kicker'     => $kicker,
            'category'   => $category,
            'schedule'   => $schedule,
            'date'       => $date,
            'weekday'    => $weekday,
            'time'       => $time,
            'location'   => $location,
            'link'       => $link,
            'mediaType'  => $mediaType,
            'image'      => $image,
            'canva'      => $canva,
            'thumb'      => $thumb,
            'colorIndex' => $colorIndex,
            'aspect'     => $aspect,
            'serif'      => empty($p['serif']) === false ? 1 : 0,
            'overlay'    => empty($p['overlay']) === false ? 1 : 0,
        ]];
    }

    /**
     * When a notice happens, in words: "Sun 8 Nov, 10:45am", "Every Sunday,
     * 10:45am", or an empty string when it has neither a day nor a time.
     *
     * The stored date and time are readings on a clock, so they are formatted
     * as text through I18n and never turned into a moment (#777).
     *
     * With a zone and a row that carries the schedule columns (#1257) the words come from
     * `NoticeboardSchedule::whenLabel()`, so an end time, "all day", a repeat or a run of days
     * read the same on every surface.
     *
     * @param array<string,mixed> $row scheduleType, eventDate, weekday, eventTime (and, after migration 496, the schedule columns)
     */
    public static function whenWords(array $row, ?string $zone = null): string
    {
        if ($zone !== null && array_key_exists('scheduleRule', $row) === true) {
            return NoticeboardSchedule::whenLabel($row, $zone, ', ');
        }
        $time  = substr((string) ($row['eventTime'] ?? ''), 0, 5);
        $clock = preg_match('/^\d{2}:\d{2}$/', $time) === 1
            ? NoticeboardSchedule::clockWords($time) : '';
        $day = '';
        if (($row['scheduleType'] ?? '') === 'weekly') {
            $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            $name  = ($row['weekday'] ?? null) !== null ? ($names[(int) $row['weekday']] ?? '') : '';
            $day   = $name !== '' ? 'Every ' . $name : '';
        } elseif ((string) ($row['eventDate'] ?? '') !== '') {
            $day = I18n::formatClockDateTime((string) $row['eventDate'] . ' 00:00', 'D j M');
        }

        return $day !== '' && $clock !== '' ? $day . ', ' . $clock : $day . $clock;
    }
}
