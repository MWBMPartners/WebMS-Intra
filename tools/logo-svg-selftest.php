<?php
// Path: tools/logo-svg-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: uploaded logos (SVG, PNG, animated SVG and APNG) are made safe 🛡️
 * -----------------------------------------------------------------------------
 * Feeds Portal\Core\SvgSanitiser and Portal\Core\PngInspector hostile files and
 * ordinary ones. Each hostile file must be REFUSED or come out with the
 * dangerous part gone; each ordinary file must come out still holding what
 * makes it a logo. It also checks the facts the rest of the logo feature leans
 * on (the resolver's names, the protective headers of `brand/logo`).
 *
 * Needs no database and no server. Run: php tools/logo-svg-selftest.php
 *
 * WHAT IT CANNOT PROVE: that a real browser would not run something we did not
 * think of (the sanitiser keeps only a short allow-list, which is why that risk
 * is small, and the file is served with a sandboxing header as a second wall),
 * or that a moving logo does not flash.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$web = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web';
require_once $web . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'SvgSanitiser.php';
require_once $web . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'PngInspector.php';

use Portal\Core\PngInspector;
use Portal\Core\SvgSanitiser;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok, string $saw = ''): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ok    $what\n";
    } else {
        $failed++;
        echo "  FAIL  $what" . ($saw !== '' ? "  (saw: $saw)" : '') . "\n";
    }
}

$NS  = 'xmlns="http://www.w3.org/2000/svg"';
$svg = static fn (string $inner, string $attrs = 'viewBox="0 0 10 10"'): string => '<svg ' . $NS . ' ' . $attrs . '>' . $inner . '</svg>';

/**
 * A hostile sample passes when it is refused, or when the output no longer
 * contains any of the $mustNotContain words (compared without capitals).
 *
 * @param list<string> $mustNotContain
 */
function hostile(string $name, string $input, array $mustNotContain): void
{
    $r = SvgSanitiser::sanitise($input);
    if ($r['ok'] === false) {
        check("hostile refused: $name", true);
        return;
    }
    $out = strtolower((string) $r['svg']);
    foreach ($mustNotContain as $word) {
        if (str_contains($out, strtolower($word)) === true) {
            check("hostile neutralised: $name", false, "output still holds '$word'");
            return;
        }
    }
    check("hostile neutralised: $name", true);
}

echo "Hostile samples\n";
hostile('script element', $svg('<script>alert(1)</script><rect width="5" height="5"/>'), ['<script', 'alert']);
hostile('script in CDATA', $svg('<script><![CDATA[alert(1)]]></script>'), ['script', 'alert']);
hostile('onload on root', '<svg ' . $NS . ' viewBox="0 0 1 1" onload="alert(1)"><rect width="1" height="1"/></svg>', ['onload', 'alert']);
hostile('onclick on a shape', $svg('<rect width="5" height="5" onclick="alert(1)"/>'), ['onclick', 'alert']);
hostile('onmouseover mixed case', $svg('<rect width="5" height="5" OnMouseOver="alert(1)"/>'), ['onmouseover', 'alert']);
hostile('javascript: href on use', $svg('<use href="javascript:alert(1)"/>'), ['javascript']);
hostile('javascript: xlink:href', '<svg ' . $NS . ' xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 1 1"><use xlink:href="javascript:alert(1)"/></svg>', ['javascript']);
hostile('anchor with javascript:', $svg('<a href="javascript:alert(1)"><rect width="5" height="5"/></a>'), ['javascript', '<a']);
hostile('external image element', $svg('<image href="https://evil.example/x.png" width="5" height="5"/>'), ['evil.example', '<image']);
hostile('data: URI image', $svg('<image href="data:image/svg+xml;base64,PHN2Zy8+" width="5" height="5"/>'), ['data:', '<image']);
// A <use> that loops, chains or is repeated too often is refused outright (it multiplies what is drawn).
foreach ([
    'a use that holds itself'   => $svg('<g id="a"><use href="#a"/></g>'),
    'a use that repeats a use'  => $svg('<g id="a"><use href="#b"/></g><g id="b"><rect width="1" height="1"/></g><use href="#a"/>'),
    'twenty-one uses'           => $svg('<g id="a"><rect width="1" height="1"/></g>' . str_repeat('<use href="#a"/>', 21)),
] as $what => $bytes) {
    $r = SvgSanitiser::sanitise($bytes);
    check('refused: ' . $what, $r['ok'] === false && str_starts_with((string) $r['why'], 'That ') === true, (string) $r['why']);
}
check('a plain use of a plain shape is still accepted', SvgSanitiser::sanitise($svg('<g id="a"><rect width="1" height="1"/></g><use href="#a"/><use href="#a"/>'))['ok'] === true);
hostile('external use reference', $svg('<use href="https://evil.example/a.svg#x"/>'), ['evil.example']);
hostile('external fill url()', $svg('<rect width="5" height="5" fill="url(https://evil.example/p.svg#a)"/>'), ['evil.example']);
hostile('external url() in style attr', $svg('<rect width="5" height="5" style="fill:url(//evil.example/a)"/>'), ['evil.example']);
hostile('style @import', $svg('<style>@import url(https://evil.example/x.css);</style><rect width="5" height="5"/>'), ['evil.example', '@import']);
hostile('style with url()', $svg('<style>rect{fill:url(https://evil.example/a)}</style><rect width="5" height="5"/>'), ['evil.example']);
hostile('style with css escape', $svg('<style>rect{background:\\75rl(https://evil.example)}</style>'), ['evil.example', '\\75']);
hostile('style expression()', $svg('<rect width="5" height="5" style="width:expression(alert(1))"/>'), ['expression', 'alert']);
hostile('style -moz-binding', $svg('<rect width="5" height="5" style="-moz-binding:url(x)"/>'), ['binding']);
hostile('foreignObject with html', $svg('<foreignObject width="5" height="5"><div xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></div></foreignObject>'), ['foreignobject', 'alert', '<div']);
hostile('nested foreignObject', $svg('<g><g><foreignObject><foreignObject><iframe xmlns="http://www.w3.org/1999/xhtml" src="javascript:alert(1)"/></foreignObject></foreignObject></g></g>'), ['foreignobject', 'iframe', 'alert']);
hostile('iframe in svg namespace', $svg('<iframe src="https://evil.example"/>'), ['iframe', 'evil.example']);
hostile('embed / object', $svg('<object data="https://evil.example"/><embed src="https://evil.example"/>'), ['evil.example']);
hostile('filter feImage external', $svg('<filter id="f"><feImage href="https://evil.example/x"/></filter>'), ['evil.example', 'feimage']);
hostile('XHTML script in other namespace', $svg('<script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script>'), ['alert']);
hostile('processing instruction', '<?xml-stylesheet href="https://evil.example/x.css"?>' . $svg('<rect width="1" height="1"/>'), ['evil.example']);
hostile('comment hiding script', $svg('<!-- <script>alert(1)</script> --><rect width="1" height="1"/>'), ['alert', '<!--']);
hostile('attribute value with markup', $svg('<rect width="5" height="5" fill="&lt;script&gt;alert(1)&lt;/script&gt;"/>'), ['alert']);
hostile('text holding html', $svg('<text>&lt;img src=x onerror=alert(1)&gt;</text>'), ['<img']);

echo "\nRefused outright\n";
$refused = [
    'UTF-7 encoding declaration' => '<?xml version="1.0" encoding="UTF-7"?>' . $svg('<rect width="1" height="1"/>'),
    'DOCTYPE'                 => '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . $svg('<rect width="1" height="1"/>'),
    'entity expansion'        => '<!DOCTYPE svg [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]>' . $svg('<text>&b;</text>'),
    'external entity (file)'  => '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $svg('<text>&x;</text>'),
    'lowercase doctype'       => '<!doctype svg>' . $svg('<rect/>'),
    'not xml at all'          => 'this is not a picture',
    'broken xml'              => '<svg ' . $NS . ' viewBox="0 0 1 1"><rect></svg>',
    'html page'               => '<html><body><script>alert(1)</script></body></html>',
    'wrong root element'      => '<div xmlns="http://www.w3.org/1999/xhtml">hi</div>',
    'svg without namespace'   => '<svg viewBox="0 0 1 1"><rect width="1" height="1"/></svg>',
    'svg in another namespace'=> '<svg xmlns="http://example.com/other" viewBox="0 0 1 1"/>',
    'no size at all'          => '<svg ' . $NS . '><rect width="1" height="1"/></svg>',
    'empty file'              => '',
    'too big'                 => $svg('<desc>' . str_repeat('a', SvgSanitiser::MAX_BYTES) . '</desc>'),
    'not utf-8'               => "<svg $NS viewBox=\"0 0 1 1\"><text>\xFF\xFE</text></svg>",
    'nul byte'                => $svg("<text>a\0b</text>"),
    'too deep'                => $svg(str_repeat('<g>', SvgSanitiser::MAX_DEPTH + 5) . str_repeat('</g>', SvgSanitiser::MAX_DEPTH + 5)),
    'too many elements'       => $svg(str_repeat('<rect width="1" height="1"/>', SvgSanitiser::MAX_NODES + 5)),
];
foreach ($refused as $name => $input) {
    $r = SvgSanitiser::sanitise($input);
    check("refused: $name", $r['ok'] === false && $r['svg'] === null && is_string($r['why']) === true, (string) ($r['svg'] ?? ''));
}

echo "\nOrdinary logos still pass\n";
$good = $svg(
    '<title>My church</title><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#5e6ad2"/><stop offset="1" stop-color="#222"/></linearGradient>'
    . '<clipPath id="c"><circle cx="5" cy="5" r="5"/></clipPath><style>.a{fill:#fff;stroke:url(#g)}</style></defs>'
    . '<g clip-path="url(#c)" transform="translate(0 0)"><path d="M0 0L10 0L10 10Z" fill="url(#g)" style="opacity:.9"/>'
    . '<circle class="a" cx="5" cy="5" r="2"/></g>'
    . '<text x="1" y="9" font-family="Georgia, serif" font-size="3" fill="#fff">Hello &amp; welcome</text>'
    . '<use href="#c"/>'
);
$r = SvgSanitiser::sanitise($good);
check('a normal logo is accepted', $r['ok'] === true, (string) ($r['why'] ?? ''));
$o = (string) $r['svg'];
check('gradient survives', str_contains($o, '<linearGradient') && str_contains($o, 'url(#g)'));
check('path data survives', str_contains($o, 'd="M0 0L10 0L10 10Z"'));
check('text and its escaping survive', str_contains($o, 'Hello &amp; welcome'));
check('local use reference survives', str_contains($o, '<use href="#c"'));
check('local style survives', str_contains($o, '.a{fill:#fff;stroke:url(#g)}'));
check('title survives', str_contains($o, '<title>My church</title>'));
check('viewBox survives', str_contains($o, 'viewBox="0 0 10 10"'));
check('output parses again as an SVG', SvgSanitiser::sanitise($o)['ok'] === true);
check('sanitising twice changes nothing (idempotent)', SvgSanitiser::sanitise($o)['svg'] === $o);

$withXml = "\xEF\xBB\xBF" . '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $svg('<rect width="1" height="1"/>', 'width="10" height="10"');
check('BOM and XML declaration accepted (width and height instead of viewBox)', SvgSanitiser::sanitise($withXml)['ok'] === true);
check('the XML declaration is not repeated in the output', str_contains((string) SvgSanitiser::sanitise($withXml)['svg'], '<?xml') === false);
$xl = '<svg ' . $NS . ' xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 1 1"><defs><rect id="r" width="1" height="1"/></defs><use xlink:href="#r"/></svg>';
$r = SvgSanitiser::sanitise($xl);
check('local xlink:href is kept', $r['ok'] === true && str_contains((string) $r['svg'], 'xlink:href="#r"'));
$r = SvgSanitiser::sanitise('<svg ' . $NS . ' xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="0 0 1 1"><rect width="1" height="1" inkscape:label="x"/></svg>');
check('Inkscape-style extra attributes are dropped, not fatal', $r['ok'] === true && str_contains((string) $r['svg'], 'inkscape') === false);

echo "\nHostile ANIMATED samples\n";
hostile('set changing href to javascript:', $svg('<a><set attributeName="href" to="javascript:alert(1)"/><rect width="5" height="5"/></a>'), ['javascript', 'attributename="href"']);
hostile('animate changing xlink:href', $svg('<use href="#a"><animate attributeName="xlink:href" values="javascript:alert(1)"/></use>'), ['javascript', 'xlink:href"']);
hostile('animate of an onclick attribute', $svg('<rect width="5" height="5"><animate attributeName="onclick" to="alert(1)" dur="1s"/></rect>'), ['onclick', 'alert']);
hostile('set of onload', $svg('<rect width="5" height="5"><set attributeName="onload" to="alert(1)"/></rect>'), ['onload', 'alert']);
hostile('animate with no attributeName', $svg('<rect width="5" height="5"><animate to="1" dur="1s"/></rect>'), ['<animate']);
hostile('animate values holding a url()', $svg('<rect width="5" height="5"><animate attributeName="fill" values="red;url(https://evil.example/x)" dur="2s"/></rect>'), ['evil.example']);
hostile('animate begin with an event + onbegin', $svg('<rect width="5" height="5"><animate attributeName="opacity" to="0" begin="click" dur="1s" onbegin="alert(1)"/></rect>'), ['onbegin', 'alert']);
hostile('animate begin with accessKey()', $svg('<rect width="5" height="5"><animate attributeName="opacity" to="0" begin="accessKey(a)" dur="1s"/></rect>'), ['accesskey']);
hostile('animateTransform with a bad type', $svg('<rect width="5" height="5"><animateTransform attributeName="transform" type="javascript:x" to="1" dur="1s"/></rect>'), ['javascript']);
hostile('animateMotion carrying attributeName', $svg('<rect width="5" height="5"><animateMotion attributeName="href" path="M0 0L1 1" dur="1s"/></rect>'), ['attributename']);
hostile('flashing: dur of 10ms', $svg('<rect width="5" height="5"><animate attributeName="opacity" values="0;1" dur="10ms" repeatCount="indefinite"/></rect>'), ['<animate']);
hostile('dur not a time', $svg('<rect width="5" height="5"><animate attributeName="opacity" to="0" dur="javascript:1"/></rect>'), ['javascript', '<animate']);
hostile('style @import', $svg('<style>@import "https://evil.example/a.css"; @keyframes k{from{opacity:0}to{opacity:1}}</style><rect width="5" height="5"/>'), ['evil.example', '@import']);
hostile('keyframes with external url', $svg('<style>@keyframes k{from{fill:url(https://evil.example/a)}to{fill:red}} rect{animation:k 1s infinite}</style><rect width="5" height="5"/>'), ['evil.example']);
hostile('keyframes with http url in quotes', $svg('<style>@keyframes k{from{background:url("http://evil.example/a")}to{opacity:1}}</style>'), ['evil.example']);
hostile('@font-face in style', $svg('<style>@font-face{font-family:x;src:url(https://evil.example/f.woff)}</style>'), ['evil.example', '@font-face']);
hostile('other @ rule next to keyframes', $svg('<style>@keyframes k{to{opacity:1}} @namespace x url(https://evil.example);</style>'), ['evil.example', '@namespace']);
hostile('style behaviour', $svg('<style>rect{behavior:url(#default#time2)}</style>'), ['behavior']);
// An UNCLOSED url( next to a closed one was never examined (independent check, December 2026).
hostile('unclosed url() after a closed one, in <style>', $svg('<style>rect{fill:url(#a)} svg{background:url(http://evil.example/x</style><rect width="5" height="5"/>'), ['evil.example']);
hostile('unclosed url() after a closed one, in a style attribute', $svg('<rect style="fill:url(#a);background:url(http://evil.example/y" width="5" height="5"/>'), ['evil.example']);
hostile('unclosed url() alone, in a presentation attribute', $svg('<rect fill="url(#a) url(http://evil.example/z" width="5" height="5"/>'), ['evil.example']);
// Other CSS functions that load a picture.
hostile('src() in a style attribute', $svg('<rect style="background:src(&quot;http://evil.example/a&quot;)" width="5" height="5"/>'), ['evil.example']);
hostile('image() in <style>', $svg('<style>rect{fill:image("http://evil.example/b")}</style><rect width="5" height="5"/>'), ['evil.example']);
hostile('-webkit-image-set() in a style attribute', $svg('<rect style="background:-webkit-image-set(url(#a) 1x, url(http://evil.example/c) 2x)" width="5" height="5"/>'), ['evil.example']);
hostile('cross-fade() in <style>', $svg('<style>rect{background:CROSS-FADE(url(http://evil.example/d), #fff, 50%)}</style><rect width="5" height="5"/>'), ['evil.example']);
hostile('-webkit-cross-fade() in a presentation attribute', $svg('<rect fill="-webkit-cross-fade(url(http://evil.example/e) 50%)" width="5" height="5"/>'), ['evil.example']);

$many = $svg('<rect width="1" height="1">' . str_repeat('<animate attributeName="opacity" to="0" dur="1s"/>', SvgSanitiser::MAX_ANIMATIONS + 1) . '</rect>');
check('refused: more animations than the limit (' . SvgSanitiser::MAX_ANIMATIONS . ')', SvgSanitiser::sanitise($many)['ok'] === false);

echo "\nValid animated SVGs pass\n";
$smil = $svg(
    '<rect id="r" width="5" height="5" fill="#5e6ad2">'
    . '<animate attributeName="opacity" values="1;0.4;1" dur="2s" repeatCount="indefinite"/>'
    . '<animateTransform attributeName="transform" type="rotate" from="0 5 5" to="360 5 5" dur="6s" begin="0s" repeatCount="indefinite"/>'
    . '<set attributeName="fill" to="#ff0000" begin="1s"/>'
    . '</rect><circle r="1"><animateMotion path="M0 0L5 5" dur="3s" repeatCount="indefinite"><mpath href="#r"/></animateMotion></circle>'
);
$r = SvgSanitiser::sanitise($smil);
check('SMIL (animate, animateTransform, set, animateMotion) is accepted', $r['ok'] === true, (string) ($r['why'] ?? ''));
check('...and is reported as animated', $r['animated'] === true);
check('...with its animations kept', str_contains((string) $r['svg'], '<animateTransform') && str_contains((string) $r['svg'], 'values="1;0.4;1"') && str_contains((string) $r['svg'], '<animateMotion'));
$css = $svg('<style>@keyframes pulse{0%{opacity:1}50%{opacity:.4}100%{opacity:1}} @media (prefers-reduced-motion: reduce){rect{animation:none}} rect{animation:pulse 2s infinite}</style><rect width="5" height="5"/>');
$r = SvgSanitiser::sanitise($css);
check('CSS @keyframes and a reduced-motion rule are accepted', $r['ok'] === true, (string) ($r['why'] ?? ''));
check('...and reported as animated', $r['animated'] === true);
check('a still SVG is reported as not animated', SvgSanitiser::sanitise($good)['animated'] === false);

echo "\nPNG and APNG\n";
function chunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data) & 0xFFFFFFFF);
}
function rowsFor(int $w, int $h): string
{
    return str_repeat("\x00" . str_repeat("\xFF\x00\x00\xFF", $w), $h); // red, opaque RGBA
}
function ihdr(int $w, int $h): string
{
    return chunk('IHDR', pack('NNCCCCC', $w, $h, 8, 6, 0, 0, 0));
}
function fctl(int $seq, int $w, int $h, int $x = 0, int $y = 0): string
{
    return chunk('fcTL', pack('NNNNNnnCC', $seq, $w, $h, $x, $y, 1, 10, 0, 0));
}
function apng(int $frames): string
{
    $o = PngInspector::SIGNATURE . ihdr(2, 2) . chunk('acTL', pack('NN', $frames, 0));
    $o .= fctl(0, 2, 2) . chunk('IDAT', gzcompress(rowsFor(2, 2)));
    $seq = 1;
    for ($f = 1; $f < $frames; $f++) {
        $o .= fctl($seq++, 2, 2) . chunk('fdAT', pack('N', $seq++) . gzcompress(rowsFor(2, 2)));
    }

    return $o . chunk('IEND', '');
}
$plain = PngInspector::SIGNATURE . ihdr(2, 2) . chunk('tEXt', "Comment\0secret") . chunk('IDAT', gzcompress(rowsFor(2, 2))) . chunk('IEND', '');
$r = PngInspector::inspect($plain);
check('an ordinary PNG is accepted', $r['ok'] === true && $r['animated'] === false, (string) ($r['why'] ?? ''));
check('...and its text chunk is stripped', str_contains((string) $r['clean'], 'tEXt') === false && str_contains((string) $r['clean'], 'secret') === false);
check('...and the clean copy is itself accepted', PngInspector::inspect((string) $r['clean'])['ok'] === true);

$a = apng(3);
$r = PngInspector::inspect($a);
check('a 3-frame APNG is accepted', $r['ok'] === true && $r['animated'] === true && $r['frames'] === 3, (string) ($r['why'] ?? ''));
check('...its animation chunks survive in the clean copy', str_contains((string) $r['clean'], 'acTL') && str_contains((string) $r['clean'], 'fdAT'));
check('...a still copy is made without them', $r['still'] !== null && str_contains($r['still'], 'acTL') === false && str_contains($r['still'], 'fdAT') === false && str_contains($r['still'], 'IDAT'));
check('...and the still copy is a valid, unmoving PNG', PngInspector::inspect((string) $r['still'])['ok'] === true && PngInspector::inspect((string) $r['still'])['animated'] === false);
$withMeta = str_replace(chunk('IEND', ''), chunk('eXIf', 'GPS') . chunk('iTXt', "k\0\0\0\0\0v") . chunk('IEND', ''), $a);
check('EXIF and iTXt chunks are stripped from an APNG', str_contains((string) PngInspector::inspect($withMeta)['clean'], 'eXIf') === false);

$bad = [
    'wrong signature'          => 'GIF89a' . substr($a, 6),
    'bad checksum'             => substr_replace($a, "\x07", 23, 1),
    'cut short'                => substr($a, 0, strlen($a) - 20),
    'data after IEND'          => $a . 'trailing',
    'frame count mismatch'     => str_replace(chunk('acTL', pack('NN', 3, 0)), chunk('acTL', pack('NN', 4, 0)), $a),
    'too many frames'          => PngInspector::SIGNATURE . ihdr(2, 2) . chunk('acTL', pack('NN', PngInspector::MAX_FRAMES + 1, 0)) . chunk('IEND', ''),
    'sequence gap'             => str_replace(fctl(1, 2, 2), fctl(5, 2, 2), $a),
    'frame outside the picture'=> str_replace(fctl(1, 2, 2), fctl(1, 2, 2, 5, 5), $a),
    'unknown critical chunk'   => str_replace(chunk('IEND', ''), chunk('ZZZZ', 'x') . chunk('IEND', ''), $a),
    'no picture data'          => PngInspector::SIGNATURE . ihdr(2, 2) . chunk('IEND', ''),
    'header too large'         => PngInspector::SIGNATURE . chunk('IHDR', pack('NNCCCCC', 100000, 100000, 8, 6, 0, 0, 0)) . chunk('IDAT', gzcompress('x')) . chunk('IEND', ''),
    'memory bomb (many big frames)' => (static function (): string {
        $o = PngInspector::SIGNATURE . chunk('IHDR', pack('NNCCCCC', 2048, 2048, 8, 6, 0, 0, 0)) . chunk('acTL', pack('NN', 100, 0));
        $o .= fctl(0, 2048, 2048) . chunk('IDAT', gzcompress('x'));

        return $o . chunk('IEND', '');
    })(),
    'zip bomb in IDAT'         => PngInspector::SIGNATURE . ihdr(2, 2) . chunk('IDAT', gzcompress(str_repeat("\0", 5000000), 9)) . chunk('IEND', ''),
];
foreach ($bad as $name => $bytes) {
    $r = PngInspector::inspect($bytes);
    check("refused PNG: $name", $r['ok'] === false && $r['clean'] === null, (string) ($r['why'] ?? ''));
}
check('isPng() is the one signature test', PngInspector::isPng($a) === true && PngInspector::isPng('not a png') === false);

echo "\nWhat the feature leans on\n";
$logo = (string) file_get_contents($web . '/_apps/brand/logo.php');
check('brand/logo sends nosniff', str_contains($logo, 'X-Content-Type-Options: nosniff'));
check('brand/logo sends a sandboxing Content-Security-Policy for SVG', str_contains($logo, "default-src 'none'") && str_contains($logo, 'sandbox'));
check('brand/logo sends the SVG type', str_contains($logo, 'image/svg+xml'));
check('brand/logo sanitises again before sending an SVG', str_contains($logo, 'SvgSanitiser::sanitise'));
$site = (string) file_get_contents($web . '/_core/Site.php');
check('Site has the one resolver logoFor()', str_contains($site, 'function logoFor('));
check('three shapes are named', str_contains($site, "'square', 'wide', 'signin'"));
check('three modes are named', str_contains($site, "'normal', 'dark', 'cb'"));
$ol = (string) file_get_contents($web . '/_core/OrganisationLogo.php');
check('the old single-logo upload still refuses SVG (TYPES has no svg)', preg_match("/const TYPES = \\[[^\\]]*svg/s", $ol) !== 1);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
