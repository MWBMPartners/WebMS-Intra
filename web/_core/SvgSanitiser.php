<?php
// Path: _core/SvgSanitiser.php
/**
 * -----------------------------------------------------------------------------
 * The ONE place an uploaded SVG logo is made safe 🛡️
 * -----------------------------------------------------------------------------
 * An SVG is not a picture, it is a small web page: it can hold script, event
 * handlers, links to other sites and pictures fetched from anywhere. A logo is
 * shown to everybody, including people who are not signed in, so an SVG is
 * never stored as it arrived.
 *
 * HOW IT WORKS. It does not try to find the bad parts and cut them out (a
 * list of bad things is always one idea short). It READS the file, then BUILDS
 * A NEW ONE containing only what a logo needs:
 *   - only elements on a short allow-list (shapes, paths, text, gradients,
 *     clip paths, masks, `use`, a restricted `style`);
 *   - only attributes on a short allow-list;
 *   - a value is kept only when it cannot point anywhere: `url(#name)` and
 *     `#name` references to something in the same file are fine, every other
 *     `url(...)`, `data:`, `javascript:` and `@import` is dropped;
 *   - the new file is written out by the XML library, so quoting and escaping
 *     are the library's, not ours.
 * Anything that is not on a list is DROPPED together with everything inside
 * it, never "unwrapped", so a hidden `<foreignObject>` cannot leave its
 * contents behind.
 *
 * It REFUSES (rather than guessing) a file that: is not UTF-8; carries a
 * DOCTYPE or an ENTITY (the way to make a small file expand to gigabytes, or
 * to read a file off the server); does not parse; is not an SVG; is bigger
 * than MAX_BYTES, deeper than MAX_DEPTH or has more than MAX_NODES elements;
 * or has no size at all (no viewBox and no width and height).
 *
 * WHAT IT CANNOT CATCH, said plainly:
 *   - It judges the file's meaning only as far as the lists go. A browser
 *     that gains a new way to run script from an element or attribute that is
 *     ON the lists would run it; the lists are deliberately small for that
 *     reason, and `image`, `filter`, `animate`, `set`, `a` and `foreignObject`
 *     are all off them.
 *   - CSS inside `<style>` and `style=""` is judged by looking for known
 *     dangerous words, not by a CSS parser. The check is strict (any
 *     backslash, `@`, comment or non-local `url(` drops the whole value), but
 *     it is a word list.
 *   - It cannot tell an ugly, misleading or offensive picture from a good one.
 *   - A logo that looks fine can still be enormous in detail (many path
 *     points). MAX_BYTES and MAX_NODES bound that, not the drawing's cost.
 * The second line of defence is the way the file is SERVED, never by this
 * class: `brand/logo` sends `Content-Security-Policy: default-src 'none';
 * style-src 'unsafe-inline'; sandbox`, `nosniff` and the SVG type, and the
 * portal shows it only inside an <img>, where a browser runs no script.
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

final class SvgSanitiser
{
    public const MAX_BYTES = 262144;
    public const MAX_NODES = 5000;
    public const MAX_DEPTH = 30;
    /** Most animation elements (animate, set, animateTransform, animateMotion) in one logo. */
    public const MAX_ANIMATIONS = 50;
    /** The quickest a single animation step may be, in seconds: a limit on flashing. */
    public const MIN_DURATION = 0.2;

    private const SVG_NS   = 'http://www.w3.org/2000/svg';
    private const XLINK_NS = 'http://www.w3.org/1999/xlink';

    /** Elements that may appear. Everything else is dropped with its contents. */
    private const ELEMENTS = [
        'svg', 'g', 'defs', 'title', 'desc', 'path', 'rect', 'circle', 'ellipse', 'line',
        'polyline', 'polygon', 'text', 'tspan', 'textPath', 'linearGradient',
        'radialGradient', 'stop', 'clipPath', 'mask', 'symbol', 'use', 'style',
        'animate', 'animateTransform', 'animateMotion', 'set', 'mpath',
    ];

    /** The animation elements: each is checked more strictly than anything else. */
    private const ANIMATIONS = ['animate', 'animateTransform', 'animateMotion', 'set'];

    /**
     * What an animation may change (`attributeName`). It is an allow-list of
     * how things LOOK. `href`, `xlink:href`, every `on...` name and anything
     * not listed makes the whole animation element be dropped.
     */
    private const ANIMATABLE = [
        'opacity', 'fill', 'fill-opacity', 'stroke', 'stroke-opacity', 'stroke-width',
        'stroke-dasharray', 'stroke-dashoffset', 'stroke-linecap', 'stroke-linejoin',
        'transform', 'x', 'y', 'width', 'height', 'cx', 'cy', 'r', 'rx', 'ry', 'x1', 'y1',
        'x2', 'y2', 'd', 'points', 'offset', 'stop-color', 'stop-opacity', 'visibility',
        'display', 'font-size', 'letter-spacing', 'rotate', 'dx', 'dy', 'startOffset',
        'gradientTransform', 'fx', 'fy', 'clip-path', 'mask', 'color',
    ];

    /** Elements whose child TEXT is kept (everything else keeps only child elements). */
    private const TEXT_ELEMENTS = ['title', 'desc', 'text', 'tspan', 'textPath', 'style'];

    /** Attributes that may appear, in no namespace. */
    private const ATTRIBUTES = [
        'id', 'class', 'd', 'x', 'y', 'width', 'height', 'cx', 'cy', 'r', 'rx', 'ry',
        'x1', 'y1', 'x2', 'y2', 'fx', 'fy', 'fr', 'points', 'transform', 'viewBox',
        'preserveAspectRatio', 'fill', 'fill-opacity', 'fill-rule', 'stroke',
        'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
        'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity',
        'clip-path', 'clip-rule', 'mask', 'offset', 'stop-color', 'stop-opacity',
        'gradientUnits', 'gradientTransform', 'spreadMethod', 'clipPathUnits',
        'maskUnits', 'maskContentUnits', 'font-family', 'font-size', 'font-weight',
        'font-style', 'text-anchor', 'dominant-baseline', 'letter-spacing',
        'word-spacing', 'text-decoration', 'dx', 'dy', 'rotate', 'textLength',
        'lengthAdjust', 'startOffset', 'style', 'href', 'version', 'display',
        'visibility', 'color', 'role', 'aria-label', 'aria-hidden', 'focusable',
        'attributeName', 'from', 'to', 'by', 'values', 'dur', 'begin', 'end',
        'repeatCount', 'repeatDur', 'calcMode', 'keyTimes', 'keySplines', 'keyPoints',
        'additive', 'accumulate', 'type', 'path', 'restart', 'min', 'max',
    ];

    /** @var list<string> filled by sanitise(): what was dropped, for the caller to mention. */
    private static array $dropped = [];
    private static int $animations = 0;
    private static bool $sawKeyframes = false;

    /**
     * @return array{ok:bool, svg:?string, why:?string, dropped:int, animated:bool}
     */
    public static function sanitise(string $bytes): array
    {
        self::$dropped = [];
        self::$animations = 0;
        self::$sawKeyframes = false;
        $no = static fn (string $why): array => ['ok' => false, 'svg' => null, 'why' => $why, 'dropped' => 0, 'animated' => false];

        if ($bytes === '') {
            return $no('That SVG file is empty.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            return $no('That SVG file is too big. A logo SVG can be 256 KB at most; simplify the drawing or export it again.');
        }
        // A byte-order mark is allowed and removed; any other encoding is not.
        if (str_starts_with($bytes, "\xEF\xBB\xBF") === true) {
            $bytes = substr($bytes, 3);
        }
        if (mb_check_encoding($bytes, 'UTF-8') === false || str_contains($bytes, "\0") === true) {
            return $no('That SVG file is not saved as UTF-8 text. Export it again as plain UTF-8 SVG.');
        }
        // A DOCTYPE or ENTITY is how a tiny file expands into a huge one, or
        // reads a file off the server. No logo needs either, so refuse before parsing.
        if (preg_match('/<!\s*(DOCTYPE|ENTITY|ELEMENT|ATTLIST|NOTATION)/i', $bytes) === 1) {
            return $no('That SVG file contains a document-type or entity declaration, which is not allowed in a logo. Export it again as a plain SVG.');
        }

        // An XML declaration naming any encoding but UTF-8 (UTF-7, for one) lets
        // the pattern above be written in a spelling it cannot read, and libxml
        // then decodes it. A logo has no need to name another encoding.
        if (preg_match('/^\s*<\?xml[^>]*\bencoding\s*=\s*["\']\s*(?!utf-8\s*["\'])/i', $bytes) === 1) {
            return $no('That SVG file says it is not UTF-8 text. Export it again as plain UTF-8 SVG.');
        }

        $previous = libxml_use_internal_errors(true);
        $source   = new \DOMDocument();
        // No LIBXML_NOENT (never substitute entities), LIBXML_NONET (never
        // touch the network), no DTD options at all.
        $loaded = $source->loadXML($bytes, LIBXML_NONET | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($loaded === false || $source->documentElement === null) {
            return $no('That file could not be read as an SVG picture.');
        }
        // Second line of defence: whatever spelling got past the text test, a
        // parsed document that carries a document type is refused.
        if ($source->doctype !== null) {
            return $no('That SVG file contains a document-type or entity declaration, which is not allowed in a logo. Export it again as a plain SVG.');
        }
        $root = $source->documentElement;
        if ($root->localName !== 'svg' || $root->namespaceURI !== self::SVG_NS) {
            return $no('That file is not an SVG picture (its first element is not <svg> in the SVG namespace).');
        }
        if ($root->hasAttribute('viewBox') === false && ($root->hasAttribute('width') === false || $root->hasAttribute('height') === false)) {
            return $no('That SVG has no size. Export it with a viewBox (most drawing programs do this by default).');
        }

        $out = new \DOMDocument('1.0', 'UTF-8');
        $out->formatOutput = false;
        $count = 0;
        try {
            $new = self::copyElement($root, $out, 1, $count);
            if ($new === null) {
                return $no('That file is not an SVG picture.');
            }
        } catch (\OverflowException) {
            return $no('That SVG is nested too deeply, has too many parts, or has too many animations to be a logo (limits: '
                . self::MAX_NODES . ' elements, ' . self::MAX_DEPTH . ' levels, ' . self::MAX_ANIMATIONS . ' animations).');
        }
        $out->appendChild($new);
        // A <use> that points at something holding another <use> (or at itself) lets a
        // tiny file multiply into an enormous drawing, and the node cap above counts the
        // file, not what it draws. No logo needs a <use> inside a <use>'s target, so refuse
        // it, and keep the number of <use> elements small. (Found by running the earlier
        // brand-kit checker's planted faults against this one: the only gap it showed.)
        $uses = $out->getElementsByTagNameNS(self::SVG_NS, 'use');
        if ($uses->length > 20) {
            return $no('That SVG repeats parts with too many <use> elements to be a logo (20 at most).');
        }
        foreach ($uses as $use) {
            $ref = $use->getAttribute('href') !== '' ? $use->getAttribute('href') : $use->getAttributeNS(self::XLINK_NS, 'href');
            $target = null;
            if (str_starts_with($ref, '#') === true && strlen($ref) > 1) {
                foreach ($out->getElementsByTagName('*') as $candidate) {
                    if ($candidate->getAttribute('id') === substr($ref, 1)) {
                        $target = $candidate;
                        break;
                    }
                }
            }
            if ($target instanceof \DOMElement
                && ($target->localName === 'use' || $target->getElementsByTagNameNS(self::SVG_NS, 'use')->length > 0)) {
                return $no('That SVG has parts that use each other in a loop or a chain, which a logo may not have. Simplify the drawing and export it again.');
            }
        }
        $text = $out->saveXML($new);
        if (is_string($text) === false || $text === '') {
            return $no('That SVG could not be re-written safely.');
        }

        return ['ok' => true, 'svg' => $text, 'why' => null, 'dropped' => count(self::$dropped),
            'animated' => self::$animations > 0 || self::$sawKeyframes === true];
    }

    /**
     * Copy one allowed element (and its allowed children) into the new document.
     * Throws OverflowException when a hard limit is passed, which refuses the file.
     */
    private static function copyElement(\DOMElement $from, \DOMDocument $out, int $depth, int &$count): ?\DOMElement
    {
        if ($depth > self::MAX_DEPTH || ++$count > self::MAX_NODES) {
            throw new \OverflowException('limit');
        }
        $name = $from->localName;
        $to   = $out->createElementNS(self::SVG_NS, $name);
        $isAnimation = in_array($name, self::ANIMATIONS, true);
        if ($isAnimation === true && ++self::$animations > self::MAX_ANIMATIONS) {
            throw new \OverflowException('animations');
        }
        $droppedBefore = count(self::$dropped);

        foreach (iterator_to_array($from->attributes) as $attr) {
            /** @var \DOMAttr $attr */
            $local = $attr->localName;
            $ns    = $attr->namespaceURI;
            $value = $attr->value;
            if ($ns === null || $ns === '') {
                if (in_array($local, self::ATTRIBUTES, true) === false || self::valueIsSafe($local, $value) === false) {
                    self::$dropped[] = $local;
                    continue;
                }
                $to->setAttribute($local, $value);
            } elseif ($ns === self::XLINK_NS && $local === 'href') {
                if (self::valueIsSafe('href', $value) === false) {
                    self::$dropped[] = 'xlink:href';
                    continue;
                }
                $to->setAttributeNS(self::XLINK_NS, 'xlink:href', $value);
            } elseif ($ns === 'http://www.w3.org/XML/1998/namespace' && $local === 'space' && ($value === 'preserve' || $value === 'default')) {
                $to->setAttributeNS($ns, 'xml:space', $value);
            } else {
                self::$dropped[] = $local;
            }
        }

        // An animation with ANY attribute that had to be dropped is dropped
        // whole: half an animation is a different animation, not a safe one.
        if ($isAnimation === true && (count(self::$dropped) !== $droppedBefore || self::animationIsSafe($name, $to) === false)) {
            self::$dropped[] = $name;
            self::$animations--;

            return null;
        }
        $keepText = in_array($name, self::TEXT_ELEMENTS, true);
        $styleText = '';
        foreach ($from->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                if ($child->namespaceURI !== self::SVG_NS || in_array($child->localName, self::ELEMENTS, true) === false) {
                    self::$dropped[] = $child->localName;
                    continue;
                }
                $kept = self::copyElement($child, $out, $depth + 1, $count);
                if ($kept !== null) {
                    $to->appendChild($kept);
                }
            } elseif ($keepText === true && ($child instanceof \DOMText || $child instanceof \DOMCdataSection)) {
                $styleText .= $child->data;
            }
            // Comments, processing instructions and anything else are not copied.
        }
        if ($keepText === true && $styleText !== '') {
            if ($name === 'style' && self::cssIsSafe($styleText) === false) {
                self::$dropped[] = 'style';

                return null;
            }
            if ($name === 'style' && stripos($styleText, '@keyframes') !== false) {
                self::$sawKeyframes = true;
            }
            $to->appendChild($out->createTextNode($styleText));
        }

        return $to;
    }

    /** The extra rules an animation element must meet (its attributes were already filtered). */
    private static function animationIsSafe(string $name, \DOMElement $el): bool
    {
        if ($name !== 'animateMotion') {
            $target = $el->getAttribute('attributeName');
            if (in_array($target, self::ANIMATABLE, true) === false) {
                return false; // includes href, xlink:href, on*, and a missing name
            }
        } elseif ($el->hasAttribute('attributeName') === true) {
            return false;
        }
        foreach (['begin', 'end'] as $timing) {
            // Times, offsets, "indefinite" and ids of other animations only. No
            // event names (click, load...) and no brackets.
            if ($el->hasAttribute($timing) === true
                && preg_match('/\A[A-Za-z0-9_.+\-; ]{0,200}\z/', $el->getAttribute($timing)) !== 1) {
                return false;
            }
        }
        foreach (['dur', 'repeatDur'] as $clock) {
            if ($el->hasAttribute($clock) === false) {
                continue;
            }
            $seconds = self::seconds($el->getAttribute($clock));
            if ($seconds === null || ($seconds !== INF && $seconds < self::MIN_DURATION)) {
                return false;
            }
        }
        if ($el->hasAttribute('repeatCount') === true
            && preg_match('/\A(indefinite|[0-9]+(\.[0-9]+)?)\z/', $el->getAttribute('repeatCount')) !== 1) {
            return false;
        }
        if ($name === 'animateTransform'
            && in_array($el->getAttribute('type'), ['translate', 'scale', 'rotate', 'skewX', 'skewY'], true) === false) {
            return false;
        }

        return true;
    }

    /** A SMIL clock value in seconds; INF for "indefinite"; null when it is not a plain time. */
    private static function seconds(string $v): ?float
    {
        $v = trim($v);
        if ($v === 'indefinite') {
            return INF;
        }
        if (preg_match('/\A([0-9]+(?:\.[0-9]+)?)(ms|s|min|h)?\z/', $v, $m) !== 1) {
            return null;
        }
        $n = (float) $m[1];

        return match ($m[2] ?? '') {
            'ms'  => $n / 1000,
            'min' => $n * 60,
            'h'   => $n * 3600,
            default => $n,
        };
    }

    /** Is this attribute value safe to keep? Strict on purpose. */
    private static function valueIsSafe(string $attribute, string $value): bool
    {
        if (strlen($value) > 20000) {
            return false;
        }
        if ($attribute === 'href') {
            // Only a reference to something in the same file.
            return preg_match('/\A#[A-Za-z_][A-Za-z0-9_.:-]*\z/', $value) === 1;
        }
        if ($attribute === 'style') {
            return self::cssIsSafe($value);
        }
        $lower = strtolower($value);
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F<>\\\\]/', $value) === 1) {
            return false;
        }
        foreach (['javascript:', 'vbscript:', 'data:', 'expression(', '@import', 'script:'] as $bad) {
            if (str_contains($lower, $bad) === true) {
                return false;
            }
        }

        return self::urlsAreLocal($value);
    }

    /** CSS (a style attribute, or the text of <style>): strict word-list judgement. */
    private static function cssIsSafe(string $css): bool
    {
        // The only two "@" rules allowed: naming keyframes, and a motion
        // preference. Anything else with an "@" (@import, @font-face...) fails.
        $withoutAllowedAt = preg_replace(
            ['/@keyframes\s+[A-Za-z_][A-Za-z0-9_-]*/', '/@media\s*\(\s*prefers-reduced-motion\s*:\s*(?:reduce|no-preference)\s*\)/'],
            '',
            $css
        );
        if (strlen($css) > 50000 || is_string($withoutAllowedAt) === false
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\\\\<>@]/', $withoutAllowedAt) === 1) {
            return false;
        }
        $lower = strtolower($css);
        foreach (['/*', '*/', 'javascript', 'vbscript', 'data:', 'expression', 'behavior', '-moz-binding', 'import', 'src:', 'image-set', 'element('] as $bad) {
            if (str_contains($lower, $bad) === true) {
                return false;
            }
        }

        return self::urlsAreLocal($css);
    }

    /**
     * Every `url(...)` must be `url(#name)`, optionally quoted, and no other
     * CSS function that can fetch a picture may appear at all.
     *
     * Two faults this closes (an independent check found both):
     * an UNCLOSED `url(` was never looked at once any CLOSED one existed, so
     * the number of `url(` openings must equal the number of closed calls
     * examined; and `src(`, `image(`, `image-set(`, `cross-fade(` (with or
     * without a `-webkit-` style prefix) load pictures too, so they are
     * refused outright. A refused file is REFUSED, never quietly repaired.
     */
    private static function urlsAreLocal(string $text): bool
    {
        if (preg_match('/(?<![a-z0-9_-])(?:-[a-z]+-)?(?:src|image|image-set|cross-fade)\s*\(/i', $text) === 1) {
            return false;
        }
        $opened = preg_match_all('/url\s*\(/i', $text);
        $closed = preg_match_all('/url\s*\(([^)]*)\)/i', $text, $m);
        if ($opened === false || $closed === false || $opened !== $closed) {
            return false;
        }
        foreach ($m[1] as $inside) {
            if (preg_match('/\A\s*([\'"]?)#[A-Za-z_][A-Za-z0-9_.:-]*\1\s*\z/', $inside) !== 1) {
                return false;
            }
        }

        return true;
    }
}
