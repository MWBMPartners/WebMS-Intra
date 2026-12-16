<?php
// Path: tools/markdown-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: the Markdown renderer cannot be made to write attributes 🔒
 * -----------------------------------------------------------------------------
 * Portal\Core\Markdown turns members' own words (prayer requests, notes, bios,
 * project text, newsletters) into HTML. Its bare-address pass used to run over
 * the HTML the link pass had just written, so a second "https://" inside a
 * link's address was matched, swallowed the closing quote of the href and
 * opened a new <a> whose attributes the writer chose, for example
 * `autofocus onfocus=...`. On a page with no content-security policy that runs
 * with no click. Images were mangled the same way.
 *
 * Needs no database and no server. Run: php tools/markdown-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 *            All Rights Reserved.
 */

declare(strict_types=1);

require_once __DIR__ . '/../web/_core/Markdown.php';

use Portal\Core\Markdown;

$failed = 0;
$run    = 0;
$check  = static function (bool $ok, string $what, string $detail = '') use (&$failed, &$run): void {
    $run++;
    if ($ok === false) {
        $failed++;
    }
    echo ($ok === true ? '    ok    ' : '    FAIL  ') . $what . "\n";
    if ($ok === false && $detail !== '') {
        echo '          ' . $detail . "\n";
    }
};

/** Every tag in $html, as [name, attribute names]. */
$tags = static function (string $html): array {
    preg_match_all('/<([a-z0-9]+)((?:\s+[^\s>=]+(?:="[^"]*")?)*)\s*>/i', $html, $m, PREG_SET_ORDER);
    $out = [];
    foreach ($m as $t) {
        preg_match_all('/\s+([^\s>=]+)/', preg_replace('/="[^"]*"/', '', $t[2]) ?? '', $a);
        $out[] = [strtolower($t[1]), $a[1]];
    }
    return $out;
};

$payloads = [
    'a second address inside a link address'  => '[Click](https://a/https://b/autofocus/onfocus=document.title=document.domain//)',
    'the same with a quote-shaped tail'       => '[Click](https://a/https://b/" onmouseover="x)',
    'a second address inside an image'        => '![x](https://a/https://b/onerror=alert(1)//)',
];
foreach ($payloads as $words => $source) {
    $html = Markdown::render($source, ['allow_images' => true]);
    $bad  = [];
    foreach ($tags($html) as [$name, $attrs]) {
        $allowed = $name === 'a' ? ['href', 'rel'] : ($name === 'img' ? ['src', 'alt', 'loading'] : []);
        foreach ($attrs as $attr) {
            if (in_array($attr, $allowed, true) === false) {
                $bad[] = $name . ' ' . $attr;
            }
        }
    }
    $check($bad === [], $words . ': no tag carries an attribute the renderer did not write', implode(', ', $bad) . ' in ' . $html);
    $check(preg_match('/<a\b[^>]*<a\b/i', $html) !== 1, $words . ': no link is opened inside another link tag', $html);
}

$one = Markdown::render('[Click](https://a/https://b/autofocus/onfocus=x)');
$check(substr_count($one, '<a ') === 1, 'one link written, so exactly one <a>', $one);

// Ordinary use must still work (a guard that breaks the page is not kept).
$check(str_contains(Markdown::render('see https://example.com/x now'), '<a href="https://example.com/x" rel="noopener nofollow ugc">https://example.com/x</a>'), 'a bare address becomes a link');
$check(str_contains(Markdown::render('[t](https://y.org/p)'), '<a href="https://y.org/p" rel="noopener nofollow ugc">t</a>'), 'a [text](address) link becomes a link');
$img = Markdown::render('![i](https://a/b.png) https://c.d/e', ['allow_images' => true]);
$check(str_contains($img, '<img src="https://a/b.png" alt="i" loading="lazy">') && substr_count($img, '<a ') === 1, 'an image stays an image beside a bare address (it used to be mangled)', $img);
$check(str_contains(Markdown::render("x\x02 0\x02 https://q.io"), '<a href="https://q.io"') && str_contains(Markdown::render("x\x02 0\x02"), "x 0") , 'a typed marker character is removed, never obeyed');

echo "\n" . $run . ' checks: ' . ($run - $failed) . ' passed, ' . $failed . " failed.\n";
exit($failed === 0 ? 0 : 1);
