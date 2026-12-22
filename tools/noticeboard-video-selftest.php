<?php
// Path: tools/noticeboard-video-selftest.php
/**
 * Self-test for Portal\Core\NoticeboardVideo and how NoticeboardPosters::judge()
 * and ::shape() use it (#1257, D-271). Needs no database and no network.
 *
 * What it proves:
 *   A. Every accepted spelling of a YouTube and a Vimeo link gives the right id.
 *   B. Everything unsafe is refused: look-alike hosts, the host named only in the
 *      query or after an @, plain http, other schemes, a port, wrong-length or
 *      quoted ids, spaces and control characters, an over-long address.
 *   C. The canonical, player and picture addresses are built only from the id
 *      and the hash, never from the text that was pasted.
 *   D. A Vimeo look-up answer is accepted only when its picture is on Vimeo's
 *      own picture hosts; and which stored pictures are "ours to recompute".
 *   E. judge() stores a link as a video notice with the canonical address and
 *      the right picture, keeps a picture the manager typed, and takes the
 *      player address back (the board's round trip); shape() sends a stored
 *      link to the board as a player with a picture; a direct video file keeps
 *      its old behaviour; a Canva link keeps its.
 *
 * What it CANNOT prove: that YouTube or Vimeo still serve these addresses, or
 * that Vimeo answers the look-up (the one network call is not made here).
 *
 * Run: php tools/noticeboard-video-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$core = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
if (defined('PORTAL_CORE') === false) {
    define('PORTAL_CORE', rtrim($core, DIRECTORY_SEPARATOR));
}
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardVideo;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $saw = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ✓ $what\n";
    } else {
        $failed++;
        echo "  ✗ $what" . ($saw !== '' ? "  (saw: $saw)" : '') . "\n";
    }
}

$yt = 'wFhlwVMb9wY';

echo "A. Accepted spellings\n";
$ok = [
    'https://www.youtube.com/watch?v=' . $yt,
    'https://youtube.com/watch?v=' . $yt,
    'https://m.youtube.com/watch?v=' . $yt,
    'https://www.youtube.com/watch?feature=share&v=' . $yt . '&t=30s',
    'HTTPS://WWW.YOUTUBE.COM/watch?v=' . $yt,
    'https://youtu.be/' . $yt,
    'https://youtu.be/' . $yt . '?si=abc',
    'https://www.youtube.com/shorts/' . $yt,
    'https://www.youtube.com/live/' . $yt . '?feature=share',
    'https://www.youtube.com/embed/' . $yt,
    'https://www.youtube-nocookie.com/embed/' . $yt . '?rel=0&playsinline=1',
    'https://youtube-nocookie.com/embed/' . $yt,
];
foreach ($ok as $i => $u) {
    $v = NoticeboardVideo::parse($u);
    check('A' . ($i + 1) . ' YouTube: ' . $u, $v !== null && $v['provider'] === 'youtube' && $v['id'] === $yt && $v['hash'] === '', json_encode($v));
}
$vimeo = [
    ['https://vimeo.com/76979871', '76979871', ''],
    ['https://www.vimeo.com/76979871', '76979871', ''],
    ['https://vimeo.com/76979871/abcdef1234', '76979871', 'abcdef1234'],
    ['https://vimeo.com/76979871?h=abcdef1234', '76979871', 'abcdef1234'],
    ['https://player.vimeo.com/video/76979871', '76979871', ''],
    ['https://player.vimeo.com/video/76979871?h=abcdef1234&dnt=1', '76979871', 'abcdef1234'],
];
foreach ($vimeo as $i => [$u, $id, $hash]) {
    $v = NoticeboardVideo::parse($u);
    check('A' . (count($ok) + $i + 1) . ' Vimeo: ' . $u, $v !== null && $v['provider'] === 'vimeo' && $v['id'] === $id && $v['hash'] === $hash, json_encode($v));
}

echo "\nB. Refused\n";
$bad = [
    'a look-alike host with the real one as a prefix' => 'https://youtube.com.evil.example/watch?v=' . $yt,
    'a look-alike host with the real one as a suffix' => 'https://evilyoutube.com/watch?v=' . $yt,
    'the real host only in the query' => 'https://evil.example/watch?v=' . $yt . '&u=youtube.com',
    'the real host only in the path' => 'https://evil.example/www.youtube.com/watch?v=' . $yt,
    'a user name that looks like the host' => 'https://www.youtube.com@evil.example/watch?v=' . $yt,
    'a user name before the real host' => 'https://evil@www.youtube.com/watch?v=' . $yt,
    'a password' => 'https://u:p@www.youtube.com/watch?v=' . $yt,
    'plain http' => 'http://www.youtube.com/watch?v=' . $yt,
    'a script address' => 'javascript:alert(1)//www.youtube.com/watch?v=' . $yt,
    'a data address' => 'data:text/html,https://www.youtube.com/watch?v=' . $yt,
    'a protocol-relative address' => '//www.youtube.com/watch?v=' . $yt,
    'no scheme' => 'www.youtube.com/watch?v=' . $yt,
    'a port' => 'https://www.youtube.com:8443/watch?v=' . $yt,
    'the default port written out' => 'https://www.youtube.com:443/watch?v=' . $yt,
    'an id one character short' => 'https://www.youtube.com/watch?v=' . substr($yt, 0, 10),
    'an id one character long' => 'https://www.youtube.com/watch?v=' . $yt . 'x',
    'an id with a quote' => 'https://www.youtube.com/watch?v=wFhlwVMb9w"',
    'an id with a script tag' => 'https://www.youtube.com/watch?v=<script>a',
    'an id with a slash' => 'https://www.youtube.com/watch?v=wFhlwVMb/wY',
    'an id given as a list' => 'https://www.youtube.com/watch?v[]=' . $yt,
    'no id' => 'https://www.youtube.com/watch',
    'a channel page' => 'https://www.youtube.com/@somebody',
    'a playlist page' => 'https://www.youtube.com/playlist?list=PL' . str_repeat('a', 16),
    'the home page' => 'https://www.youtube.com/',
    'an embed on a non-embed host' => 'https://youtu.be/embed/' . $yt,
    'a watch path on the nocookie host' => 'https://www.youtube-nocookie.com/watch?v=' . $yt,
    'a space in the address' => 'https://www.youtube.com/watch?v=' . $yt . ' x',
    'a new line in the address' => "https://www.youtube.com/watch?v=" . $yt . "\nhttps://evil.example",
    'a backslash' => 'https://www.youtube.com\\@evil.example/watch?v=' . $yt,
    'an encoded host' => 'https://www.youtube.com%2eevil.example/watch?v=' . $yt,
    'a trailing-dot host' => 'https://www.youtube.com./watch?v=' . $yt,
    'a Vimeo id that is not digits' => 'https://vimeo.com/abc',
    'a Vimeo id of 13 digits' => 'https://vimeo.com/1234567890123',
    'a Vimeo channel page' => 'https://vimeo.com/channels/staffpicks',
    'a Vimeo hash that is not hex' => 'https://vimeo.com/76979871/zzzzzzzzzz',
    'a Vimeo look-alike host' => 'https://vimeo.com.evil.example/76979871',
    'a Vimeo player on another path' => 'https://player.vimeo.com/api/76979871',
    'a Vimeo user name trick' => 'https://vimeo.com@evil.example/76979871',
    'a Vimeo watch path on the player host' => 'https://player.vimeo.com/76979871',
    'an empty string' => '',
    'only spaces' => '   ',
    'an address over 1024 characters' => 'https://www.youtube.com/watch?v=' . $yt . '&x=' . str_repeat('a', 1100),
];
foreach ($bad as $what => $u) {
    check('B ' . $what . ' is refused', NoticeboardVideo::parse($u) === null, json_encode(NoticeboardVideo::parse($u)));
}

echo "\nC. Built addresses\n";
$v = NoticeboardVideo::parse('https://youtu.be/' . $yt . '?si=abc');
check('C1 YouTube canonical address', $v !== null && NoticeboardVideo::canonicalUrl($v) === 'https://www.youtube.com/watch?v=' . $yt);
check('C2 YouTube player is the privacy-enhanced one', $v !== null && NoticeboardVideo::embedUrl($v) === 'https://www.youtube-nocookie.com/embed/' . $yt . '?rel=0&playsinline=1');
check('C3 YouTube picture is its own host', $v !== null && NoticeboardVideo::thumbnailUrl($v) === 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg');
$w = NoticeboardVideo::parse('https://vimeo.com/76979871/abcdef1234?x=1');
check('C4 Vimeo canonical address keeps the key', $w !== null && NoticeboardVideo::canonicalUrl($w) === 'https://vimeo.com/76979871/abcdef1234');
check('C5 Vimeo player asks not to track, with the key', $w !== null && NoticeboardVideo::embedUrl($w) === 'https://player.vimeo.com/video/76979871?h=abcdef1234&dnt=1');
check('C6 Vimeo has no picture without a look-up', $w !== null && NoticeboardVideo::thumbnailUrl($w) === null);
$w2 = NoticeboardVideo::parse('https://vimeo.com/76979871');
check('C7 Vimeo without a key', $w2 !== null && NoticeboardVideo::canonicalUrl($w2) === 'https://vimeo.com/76979871' && NoticeboardVideo::embedUrl($w2) === 'https://player.vimeo.com/video/76979871?dnt=1');
check('C8 the two player origins are exactly the two a page must allow', NoticeboardVideo::frameOrigins() === 'https://www.youtube-nocookie.com https://player.vimeo.com');
check('C9 the player address parses back to the same video', $v !== null && NoticeboardVideo::parse(NoticeboardVideo::embedUrl($v)) === $v && $w !== null && NoticeboardVideo::parse(NoticeboardVideo::embedUrl($w)) === $w);
check('C10 the canonical address parses back to the same video', $v !== null && NoticeboardVideo::parse(NoticeboardVideo::canonicalUrl($v)) === $v && $w !== null && NoticeboardVideo::parse(NoticeboardVideo::canonicalUrl($w)) === $w);

echo "\nD. Vimeo's look-up and which pictures are ours\n";
$pic = 'https://i.vimeocdn.com/video/1234_640.jpg';
check('D1 a picture on Vimeo\'s own host is taken', NoticeboardVideo::thumbnailFromLookup(json_encode(['thumbnail_url' => $pic])) === $pic);
check('D2 a picture on another host is refused', NoticeboardVideo::thumbnailFromLookup(json_encode(['thumbnail_url' => 'https://evil.example/a.jpg'])) === null);
check('D3 a look-alike picture host is refused', NoticeboardVideo::thumbnailFromLookup(json_encode(['thumbnail_url' => 'https://vimeocdn.com.evil.example/a.jpg'])) === null);
check('D4 a bare suffix host is refused', NoticeboardVideo::thumbnailFromLookup(json_encode(['thumbnail_url' => 'https://vimeocdn.com/a.jpg'])) === null);
check('D5 plain http is refused', NoticeboardVideo::thumbnailFromLookup(json_encode(['thumbnail_url' => 'http://i.vimeocdn.com/a.jpg'])) === null);
check('D6 YouTube\'s host does not count as a Vimeo picture', NoticeboardVideo::thumbnailFromLookup(json_encode(['thumbnail_url' => 'https://i.ytimg.com/vi/x/a.jpg'])) === null);
check('D7 not JSON, no picture, a list instead of text', NoticeboardVideo::thumbnailFromLookup('<html>') === null
    && NoticeboardVideo::thumbnailFromLookup('{}') === null && NoticeboardVideo::thumbnailFromLookup('{"thumbnail_url":["x"]}') === null);
check('D8 our own pictures are recognised', NoticeboardVideo::isOwnThumbnail('https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg') && NoticeboardVideo::isOwnThumbnail($pic));
check('D9 a manager\'s own picture is not ours', NoticeboardVideo::isOwnThumbnail('https://example.org/mine.jpg') === false && NoticeboardVideo::isOwnThumbnail('/uploads/a.png') === false && NoticeboardVideo::isOwnThumbnail('') === false);

echo "\nE. The notice: judge() and shape()\n";
$base = ['title' => 'Harvest film', 'category' => 'Community', 'schedule' => 'once', 'date' => '', 'aspect' => '4/3', 'colorIndex' => 0];
$j = NoticeboardPosters::judge($base + ['image' => 'https://youtu.be/' . $yt . '?si=zz', 'mediaType' => 'image', 'canva' => '', 'thumb' => '']);
$vals = $j['values'] ?? [];
check('E1 a YouTube link saves as a video notice with the canonical address', ($vals['mediaType'] ?? '') === 'video' && ($vals['image'] ?? '') === 'https://www.youtube.com/watch?v=' . $yt && ($vals['canva'] ?? 'x') === '', json_encode($vals));
check('E2 and its picture is YouTube\'s, with no Vimeo look-up asked for', ($vals['thumb'] ?? '') === 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg' && ($j['needsVimeoPicture'] ?? null) === false);
$j = NoticeboardPosters::judge($base + ['image' => 'https://vimeo.com/76979871', 'canva' => '', 'thumb' => '']);
check('E3 a Vimeo link asks for the look-up and has no picture yet', ($j['needsVimeoPicture'] ?? null) === true && ($j['values']['thumb'] ?? 'x') === '' && ($j['values']['mediaType'] ?? '') === 'video');
$j = NoticeboardPosters::judge($base + ['image' => 'https://youtu.be/' . $yt, 'thumb' => 'https://example.org/mine.jpg']);
check('E4 a picture the manager typed is kept', ($j['values']['thumb'] ?? '') === 'https://example.org/mine.jpg' && ($j['needsVimeoPicture'] ?? null) === false);
$j = NoticeboardPosters::judge($base + ['image' => 'https://youtu.be/AAAAAAAAAAA', 'thumb' => 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg']);
check('E5 changing the link replaces our old picture', ($j['values']['thumb'] ?? '') === 'https://i.ytimg.com/vi/AAAAAAAAAAA/hqdefault.jpg');
// The board's round trip: shape() sends the player; saving it back must give the same video notice.
$row = ['posterID' => 5, 'revision' => 2, 'title' => 'Harvest film', 'kicker' => '', 'category' => 'Community', 'scheduleType' => 'once',
    'eventDate' => null, 'weekday' => null, 'eventTime' => null, 'location' => '', 'link' => '', 'mediaType' => 'video',
    'mediaUrl' => 'https://www.youtube.com/watch?v=' . $yt, 'canvaUrl' => '', 'thumbUrl' => 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg',
    'colorIndex' => 0, 'aspect' => '4/3', 'useSerif' => 0, 'showOverlay' => 0];
$shape = NoticeboardPosters::shape($row);
check('E6 the board is sent a player and a picture, in the Canva shape', $shape['mediaType'] === 'canva' && $shape['image'] === ''
    && $shape['canva'] === 'https://www.youtube-nocookie.com/embed/' . $yt . '?rel=0&playsinline=1'
    && $shape['thumb'] === $row['thumbUrl'] && $shape['videoSite'] === 'YouTube' && $shape['videoUrl'] === $row['mediaUrl'], json_encode($shape));
$back = NoticeboardPosters::judge($shape);
check('E7 saving that back (a title change) stores the same video notice', ($back['values']['mediaType'] ?? '') === 'video'
    && ($back['values']['image'] ?? '') === $row['mediaUrl'] && ($back['values']['canva'] ?? 'x') === '' && ($back['values']['thumb'] ?? '') === $row['thumbUrl'], json_encode($back['values'] ?? $back));
$vrow = array_merge($row, ['mediaUrl' => 'https://vimeo.com/76979871', 'thumbUrl' => $pic]);
$vshape = NoticeboardPosters::shape($vrow);
check('E8 a Vimeo notice is sent the same way, named Vimeo', $vshape['videoSite'] === 'Vimeo' && $vshape['canva'] === 'https://player.vimeo.com/video/76979871?dnt=1', json_encode($vshape));
$vback = NoticeboardPosters::judge($vshape);
check('E9 its round trip keeps the video and asks for a fresh look-up only because the picture is ours to recompute', ($vback['values']['image'] ?? '') === 'https://vimeo.com/76979871' && ($vback['needsVimeoPicture'] ?? null) === true);
// Not a video link: old behaviour.
$j = NoticeboardPosters::judge($base + ['image' => 'https://example.org/clip.mp4', 'mediaType' => 'video']);
check('E10 a direct video file keeps its old behaviour', ($j['values']['mediaType'] ?? '') === 'video' && ($j['values']['image'] ?? '') === 'https://example.org/clip.mp4' && ($j['needsVimeoPicture'] ?? null) === false);
$fileShape = NoticeboardPosters::shape(array_merge($row, ['mediaUrl' => 'https://example.org/clip.mp4', 'thumbUrl' => '']));
check('E11 and is sent as a video file, not a player', $fileShape['mediaType'] === 'video' && $fileShape['image'] === 'https://example.org/clip.mp4' && $fileShape['videoSite'] === '');
$j = NoticeboardPosters::judge($base + ['image' => '', 'canva' => 'https://www.canva.com/design/abc/view', 'mediaType' => 'canva']);
check('E12 a Canva link keeps its old behaviour', ($j['values']['mediaType'] ?? '') === 'canva' && ($j['values']['canva'] ?? '') === 'https://www.canva.com/design/abc/view');
$j = NoticeboardPosters::judge($base + ['image' => '', 'canva' => 'https://evil.example/embed/' . $yt]);
check('E13 a player address on another host is not taken for a video', ($j['values']['mediaType'] ?? '') === 'text' && ($j['values']['canva'] ?? 'x') === '');
$j = NoticeboardPosters::judge($base + ['image' => 'https://youtube.com.evil.example/watch?v=' . $yt, 'mediaType' => 'video']);
check('E14 a look-alike link is stored as an ordinary address, not turned into a player', ($j['needsVimeoPicture'] ?? null) === false && ($j['values']['image'] ?? '') === 'https://youtube.com.evil.example/watch?v=' . $yt && ($j['values']['thumb'] ?? 'x') === '');
$fakeRow = array_merge($row, ['mediaUrl' => 'https://youtube.com.evil.example/watch?v=' . $yt]);
$fs = NoticeboardPosters::shape($fakeRow);
check('E15 and a look-alike stored link is never sent as a player', $fs['mediaType'] === 'video' && $fs['canva'] === '' && $fs['videoSite'] === '');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
