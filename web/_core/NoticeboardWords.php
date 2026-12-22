<?php
// Path: _core/NoticeboardWords.php
/**
 * -----------------------------------------------------------------------------
 * NoticeboardWords — the board's own words in the reader's language (#1257, B5)
 * -----------------------------------------------------------------------------
 * The board is a script that draws its own screen. Every word it shows is looked
 * up, as the English text, in a list this class builds from the language files:
 * the keys `noticeboard.w.*` of `_lang/en.php` give the English, the same keys in
 * the reader's language file give the translation. A word with no translation is
 * simply left out of the list, so the board shows the English: a missing
 * translation can never print a key or a blank.
 *
 * This is the ONE place that list is made. English readers get an empty list.
 *
 * What it does NOT cover (said plainly): words the portal's server sends in its
 * answers (error messages from the save, upload and count handlers), words typed
 * by a board's managers (titles, places, categories, details), and the dates and
 * times, which the server words itself. Those stay as they are.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardWords
{
    /** 🔑 The prefix of the keys this class reads. Nothing else in a language file is sent to the browser. */
    public const PREFIX = 'noticeboard.w.';

    /**
     * English text => translated text, for the given language.
     *
     * @param string $locale  language code such as `cy`; `en` (or anything unreadable) gives an empty list
     * @param string $langDir the folder holding `en.php`, `cy.php` and the rest
     * @return array<string,string>
     */
    public static function forLocale(string $locale, string $langDir): array
    {
        if (preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})?$/', $locale) !== 1 || $locale === 'en') {
            return [];
        }
        $english = self::read($langDir . DIRECTORY_SEPARATOR . 'en.php');
        $other   = self::read($langDir . DIRECTORY_SEPARATOR . $locale . '.php');
        $words   = [];
        foreach ($english as $key => $text) {
            if (is_string($key) === false || str_starts_with($key, self::PREFIX) === false || is_string($text) === false) {
                continue;
            }
            $translated = $other[$key] ?? null;
            // 🪧 Only a real translation travels: an empty or unchanged one adds nothing.
            if (is_string($translated) === true && trim($translated) !== '' && $translated !== $text) {
                $words[$text] = $translated;
            }
        }
        return $words;
    }

    /** @return array<string,mixed> */
    private static function read(string $file): array
    {
        if (is_readable($file) === false) {
            return [];
        }
        $loaded = require $file;
        return is_array($loaded) === true ? $loaded : [];
    }
}
