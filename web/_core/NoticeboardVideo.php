<?php
// Path: _core/NoticeboardVideo.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard video links: YouTube and Vimeo (#1257, D-271) 🎬
 * -----------------------------------------------------------------------------
 * A notice's "video" can be a link to a YouTube or Vimeo page. A watch page is
 * not a video FILE, so the board used to show a blank card and play nothing.
 * This class is the ONE place that:
 *
 *   - recognises such a link (`parse()`), strictly: https only, the host
 *     compared WHOLE against a short list (never a substring, so
 *     `youtube.com.evil.example` and `evil.example/?v=...` are refused), no
 *     user name, password or port in the address, and an id of exactly the
 *     right shape (YouTube: 11 letters, digits, `_` or `-`; Vimeo: digits);
 *   - writes the one canonical address that is stored (`canonicalUrl()`);
 *   - writes the player address that is framed (`embedUrl()`: YouTube's
 *     privacy-enhanced player, or Vimeo's player), and the picture address
 *     (`thumbnailUrl()`, YouTube only: Vimeo's picture needs one look-up,
 *     done ONCE when the notice is saved, `fetchVimeoThumbnail()`);
 *   - says whether a stored picture address is one of ours to recompute
 *     (`isOwnThumbnail()`), as opposed to one a manager typed themselves.
 *
 * WHAT IT COSTS A VIEWER: every person who sees the board contacts the video
 * company to load the picture, whether or not they play the video, and the
 * player when they open the notice. The owner chose that over copying the
 * picture to this portal (D-271), and the two companies are named on both
 * privacy pages (`OutsideServices::NAMED['embeddedContent']`).
 *
 * WHAT IT CANNOT DO: it cannot tell a private or deleted video from a public
 * one (the player then shows the company's own message), and it does not check
 * that the Vimeo look-up's picture really belongs to the video — it checks only
 * that the picture is served from Vimeo's own picture hosts.
 *
 * Nothing here echoes anything: callers escape what they print.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   see _core/version.php
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardVideo
{
    /** The longest address looked at; the notice's own address limit is 1024. */
    private const MAX_LENGTH = 1024;

    /** YouTube's own hosts that carry a watch, shorts, live or embed path. */
    private const YOUTUBE_HOSTS = ['youtube.com', 'www.youtube.com', 'm.youtube.com'];

    /** The privacy-enhanced player's hosts (embed paths only). */
    private const NOCOOKIE_HOSTS = ['youtube-nocookie.com', 'www.youtube-nocookie.com'];

    /** Vimeo's page hosts. */
    private const VIMEO_HOSTS = ['vimeo.com', 'www.vimeo.com'];

    /** Vimeo's player host (`/video/<id>` only). */
    private const VIMEO_PLAYER_HOST = 'player.vimeo.com';

    /** Hosts that serve a picture we may keep as a notice's thumbnail. */
    private const YOUTUBE_PICTURE_HOST = 'i.ytimg.com';
    private const VIMEO_PICTURE_SUFFIX = '.vimeocdn.com';

    /** Vimeo's look-up of a link's details (the only thing the portal asks Vimeo's server). */
    private const VIMEO_LOOKUP = 'https://vimeo.com/api/oembed.json?url=';

    /**
     * Recognise a YouTube or Vimeo address.
     *
     * @return array{provider:string, id:string, hash:string}|null `hash` is Vimeo's
     *         unlisted-video key ('' when there is none and always '' for YouTube).
     */
    public static function parse(string $url): ?array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_LENGTH) {
            return null;
        }
        // No control characters, spaces, backslashes or quotes anywhere: none belongs in an address
        // we will print, and several are how a parser and a browser come to disagree.
        if (preg_match('/[\x00-\x20\x7f\\\\"\'<>`]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if (is_array($parts) === false) {
            return null;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        if (isset($parts['user']) === true || isset($parts['pass']) === true || isset($parts['port']) === true) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || str_ends_with($host, '.') === true) {
            return null;
        }
        $path  = (string) ($parts['path'] ?? '');
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        $youtubeId = '/^[A-Za-z0-9_-]{11}$/';

        if (in_array($host, self::YOUTUBE_HOSTS, true) === true) {
            if ($path === '/watch') {
                $v = $query['v'] ?? null;
                return is_string($v) === true && preg_match($youtubeId, $v) === 1 ? self::made('youtube', $v, '') : null;
            }
            if (preg_match('#^/(?:shorts|live|embed)/([A-Za-z0-9_-]{11})/?$#', $path, $m) === 1) {
                return self::made('youtube', $m[1], '');
            }
            return null;
        }
        if ($host === 'youtu.be') {
            return preg_match('#^/([A-Za-z0-9_-]{11})/?$#', $path, $m) === 1 ? self::made('youtube', $m[1], '') : null;
        }
        if (in_array($host, self::NOCOOKIE_HOSTS, true) === true) {
            return preg_match('#^/embed/([A-Za-z0-9_-]{11})/?$#', $path, $m) === 1 ? self::made('youtube', $m[1], '') : null;
        }
        if (in_array($host, self::VIMEO_HOSTS, true) === true) {
            // vimeo.com/<id>, vimeo.com/<id>/<hash> (an unlisted video), or vimeo.com/<id>?h=<hash>.
            if (preg_match('#^/(\d{1,12})(?:/([0-9a-f]{8,16}))?/?$#', $path, $m) !== 1) {
                return null;
            }
            $hash = $m[2] ?? '';
            if ($hash === '') {
                $hash = self::hashFrom($query);
            }
            return self::made('vimeo', $m[1], $hash);
        }
        if ($host === self::VIMEO_PLAYER_HOST) {
            return preg_match('#^/video/(\d{1,12})/?$#', $path, $m) === 1
                ? self::made('vimeo', $m[1], self::hashFrom($query)) : null;
        }

        return null;
    }

    /** The one address that is stored for a notice, so every spelling of a link reads the same. */
    public static function canonicalUrl(array $video): string
    {
        if ($video['provider'] === 'youtube') {
            return 'https://www.youtube.com/watch?v=' . $video['id'];
        }

        return 'https://vimeo.com/' . $video['id'] . ($video['hash'] !== '' ? '/' . $video['hash'] : '');
    }

    /** The two player origins a page that opens a video notice must allow in its frame rule. */
    public static function frameOrigins(): string
    {
        return 'https://www.youtube-nocookie.com https://player.vimeo.com';
    }

    /** The player address that is put in a frame. */
    public static function embedUrl(array $video): string
    {
        if ($video['provider'] === 'youtube') {
            return 'https://www.youtube-nocookie.com/embed/' . $video['id'] . '?rel=0&playsinline=1';
        }

        // dnt=1 asks Vimeo not to track the viewer.
        return 'https://player.vimeo.com/video/' . $video['id'] . '?' . ($video['hash'] !== '' ? 'h=' . $video['hash'] . '&' : '') . 'dnt=1';
    }

    /** YouTube's picture address; null for Vimeo, whose picture needs a look-up at save time. */
    public static function thumbnailUrl(array $video): ?string
    {
        return $video['provider'] === 'youtube' ? 'https://i.ytimg.com/vi/' . $video['id'] . '/hqdefault.jpg' : null;
    }

    /**
     * True for a picture address of the kind this class itself stores (YouTube's
     * i.ytimg.com or one of Vimeo's picture hosts), which may be recomputed when
     * the link changes. A picture a manager typed on another host is theirs.
     */
    public static function isOwnThumbnail(string $url): bool
    {
        return self::pictureHostOk($url, true);
    }

    /** Read a Vimeo look-up answer: its picture address, only when it is on Vimeo's own picture hosts. */
    public static function thumbnailFromLookup(string $json): ?string
    {
        $data = json_decode($json, true);
        if (is_array($data) === false) {
            return null;
        }
        $url = $data['thumbnail_url'] ?? null;
        if (is_string($url) === false || strlen($url) > self::MAX_LENGTH) {
            return null;
        }
        $url = trim($url);

        return self::pictureHostOk($url, false) === true ? $url : null;
    }

    /**
     * Ask Vimeo, ONCE, for a video's picture. Called only when a notice is saved,
     * never when a page is drawn. Any failure answers null: the notice is saved
     * with no picture and the manager is told why.
     */
    public static function fetchVimeoThumbnail(array $video): ?string
    {
        if ($video['provider'] !== 'vimeo') {
            return null;
        }
        $answer = SafeFetch::get(self::VIMEO_LOOKUP . rawurlencode(self::canonicalUrl($video)), [
            'maxBytes'              => 65536,
            'timeoutSeconds'        => 8,
            'connectTimeoutSeconds' => 4,
            'maxRedirects'          => 1,
            'httpsOnly'             => true,
            'accept'                => 'application/json',
            'purpose'               => 'noticeboard video picture',
        ]);
        if ($answer['ok'] !== true) {
            return null;
        }

        return self::thumbnailFromLookup($answer['body']);
    }

    /** @return array{provider:string, id:string, hash:string} */
    private static function made(string $provider, string $id, string $hash): array
    {
        return ['provider' => $provider, 'id' => $id, 'hash' => $hash];
    }

    /** @param array<mixed> $query */
    private static function hashFrom(array $query): string
    {
        $h = $query['h'] ?? null;

        return is_string($h) === true && preg_match('/^[0-9a-f]{8,16}$/', $h) === 1 ? $h : '';
    }

    /** An https picture on one of the two picture hosts (YouTube's only when $allowYoutube). */
    private static function pictureHostOk(string $url, bool $allowYoutube): bool
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f\\\\"\'<>`]/', $url) === 1) {
            return false;
        }
        $parts = parse_url($url);
        if (is_array($parts) === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || isset($parts['user']) === true || isset($parts['pass']) === true || isset($parts['port']) === true
        ) {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($allowYoutube === true && $host === self::YOUTUBE_PICTURE_HOST) {
            return true;
        }

        return strlen($host) > strlen(self::VIMEO_PICTURE_SUFFIX) && str_ends_with($host, self::VIMEO_PICTURE_SUFFIX) === true;
    }
}
