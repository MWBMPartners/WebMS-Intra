<?php
// Path: _core/ReleaseNotes.php
/**
 * -----------------------------------------------------------------------------
 * Finding and showing the release notes and the change log 📰 (#1168, D-225)
 * -----------------------------------------------------------------------------
 * The ONE place that finds the two documents Admin → Release Notes shows, and
 * turns their Markdown into HTML.
 *
 * WHERE THE FILES ARE
 *   - An installed copy (the package, or a deploy by SFTP) holds them at the
 *     top of the portal's own folder, beside _core: PORTAL_ROOT.
 *   - A checkout of the repository holds them one level above web/, which is
 *     PORTAL_ROOT's parent.
 * Those two places and no others. A copy that holds neither is not a fault the
 * page should explain with server paths: it says the file is not there.
 *
 * THE RENDERER is deliberately small. It escapes every character first and then
 * puts back a short list of things: headings, lists, bold, italic, inline code,
 * rules and links. Anything else is shown as the text it is. It was moved here
 * from the page so it can be tested on its own. Three changes were made with
 * the move:
 *   - a heading is one level DOWN (# becomes <h2>), because the page has its
 *     own <h1> and a document's title used to make a second one;
 *   - an indented line under a list item belongs to that item (RELEASE-NOTES.md
 *     writes long lines that way; they used to break the list apart);
 *   - a link beginning "//" or "/\" is refused: a browser reads it as another
 *     website, not as a page of this portal.
 * It cannot show tables, code blocks or nested lists as such.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1168
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class ReleaseNotes
{
    /** The plain-English notes for people who use and run the portal. */
    public const NOTES = 'RELEASE-NOTES.md';

    /** The developer's change log. */
    public const CHANGELOG = 'CHANGELOG.md';

    /**
     * The readable copy of one of the two files, or null when this copy of the
     * portal holds none. Only the two names above are answered: this reads a
     * file off the server, so the name is never taken from a request.
     */
    public static function locate(string $file, string $portalRoot): ?string
    {
        if ($file !== self::NOTES && $file !== self::CHANGELOG) {
            return null;
        }
        foreach ([$portalRoot, dirname($portalRoot)] as $folder) {
            $path = $folder . DIRECTORY_SEPARATOR . $file;
            if (is_file($path) === true && is_readable($path) === true) {
                return $path;
            }
        }

        return null;
    }

    /**
     * RELEASE-NOTES.md opens with a comment telling a writer how to add a line.
     * It is not for a reader. Only a comment whose opening and closing marks
     * each stand at the start of a line is removed. Used for the notes only:
     * the change log writes about comment marks in its own sentences, and a
     * looser rule would swallow what lies between two of them.
     */
    public static function withoutWriterComment(string $markdown): string
    {
        return (string) preg_replace('/^<!--.*?^-->[ \t]*\r?$\n?/ms', '', $markdown);
    }

    /** Markdown to HTML that is safe to print. */
    public static function toHtml(string $markdown): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $markdown);
        if ($lines === false) {
            return '';
        }
        $html      = '';
        $listType  = null;   // 'ul' | 'ol' | null
        $item      = null;   // the list item still being collected
        $paragraph = '';

        $flushParagraph = static function () use (&$paragraph, &$html): void {
            if ($paragraph !== '') {
                $html .= '<p>' . self::inline(trim($paragraph)) . '</p>' . "\n";
                $paragraph = '';
            }
        };
        $flushItem = static function () use (&$item, &$html): void {
            if ($item !== null) {
                $html .= '  <li>' . self::inline(trim($item)) . '</li>' . "\n";
                $item = null;
            }
        };
        $closeList = static function () use (&$listType, &$html, $flushItem): void {
            $flushItem();
            if ($listType !== null) {
                $html .= '</' . $listType . '>' . "\n";
                $listType = null;
            }
        };

        foreach ($lines as $line) {
            // 🔚 A blank line ends a paragraph and a list.
            if (trim($line) === '') {
                $flushParagraph();
                $closeList();
                continue;
            }
            // 📏 A rule.
            if (preg_match('/^\s*---+\s*$/', $line) === 1) {
                $flushParagraph();
                $closeList();
                $html .= '<hr>' . "\n";
                continue;
            }
            // 🪧 A heading, one level down (the page owns the <h1>).
            if (preg_match('/^(#{1,4})\s+(.+)$/', $line, $m) === 1) {
                $flushParagraph();
                $closeList();
                $level = strlen($m[1]) + 1;
                $html .= '<h' . $level . '>' . self::inline(trim($m[2])) . '</h' . $level . '>' . "\n";
                continue;
            }
            // 📌 A list item: *, - or +, or a number.
            $wanted = null;
            if (preg_match('/^\s*[\*\-\+]\s+(.+)$/', $line, $m) === 1) {
                $wanted = 'ul';
            } elseif (preg_match('/^\s*\d+\.\s+(.+)$/', $line, $m) === 1) {
                $wanted = 'ol';
            }
            if ($wanted !== null) {
                $flushParagraph();
                if ($listType !== $wanted) {
                    $closeList();
                    $html .= '<' . $wanted . '>' . "\n";
                    $listType = $wanted;
                }
                $flushItem();
                $item = $m[1];
                continue;
            }
            // ↪️ An indented line under an item carries that item on.
            if ($item !== null && preg_match('/^\s/', $line) === 1) {
                $item .= ' ' . trim($line);
                continue;
            }
            // 📰 Ordinary text.
            $closeList();
            $paragraph .= ($paragraph === '' ? '' : ' ') . $line;
        }

        $flushParagraph();
        $closeList();

        return $html;
    }

    /** The marks inside one line. Escapes everything first. */
    private static function inline(string $text): string
    {
        // 🛡️ Escape first; only the markup below is put back.
        $out = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        // 🔗 [text](address): http, https, mailto, a page here, or an anchor.
        $out = (string) preg_replace_callback(
            '/\[([^\]]+)\]\(([^)]+)\)/',
            static function (array $m): string {
                $label = $m[1];                                    // already escaped
                $href  = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
                $safe  = preg_match('#^(https?|mailto):#i', $href) === 1
                    || ($href !== '' && $href[0] === '#')
                    // One slash is a page here. "//x" and "/\x" are another website.
                    || preg_match('#^/(?![/\\\\])#', $href) === 1;
                if ($safe === false) {
                    return '[' . $label . ']';
                }

                return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"'
                    . (preg_match('#^https?:#i', $href) === 1 ? ' target="_blank" rel="noopener noreferrer"' : '')
                    . '>' . $label . '</a>';
            },
            $out
        );

        // ✨ `code`, **bold**, *italic*
        $out = (string) preg_replace('/`([^`]+)`/', '<code>$1</code>', $out);
        $out = (string) preg_replace('/\*\*([^\*]+)\*\*/', '<strong>$1</strong>', $out);
        $out = (string) preg_replace('/(?<![\*])\*([^\*\n]+)\*(?![\*])/', '<em>$1</em>', $out);

        return $out;
    }
}
