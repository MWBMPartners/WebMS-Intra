<?php
// Path: _core/SettingLabels.php
/**
 * -----------------------------------------------------------------------------
 * SettingLabels 🏷️
 * -----------------------------------------------------------------------------
 * The ONE reader of the plain-English names for settings, kept in
 * _core/data/settings-labels.php. For showing to a person only: nothing here
 * decides what a setting does or who may change it.
 *
 * A key with no entry (one an administrator added, or one newer than this
 * file) falls back to the raw key with no description, so nothing is ever
 * hidden for want of a label. Every answer is plain text; the caller escapes
 * it for HTML.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved
 * @version   See web/_core/version.php
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class SettingLabels
{
    /** @var array{groups: array<string, array{0: string, 1: string}>, settings: array<string, array{0: string, 1: string}>}|null */
    private static ?array $data = null;

    /** @return array{groups: array<string, array{0: string, 1: string}>, settings: array<string, array{0: string, 1: string}>} */
    private static function data(): array
    {
        if (self::$data === null) {
            self::$data = require __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'settings-labels.php';
        }
        return self::$data;
    }

    public static function name(string $key): string
    {
        return self::data()['settings'][$key][0] ?? $key;
    }

    /** '' when there is no description for this key. */
    public static function description(string $key): string
    {
        return self::data()['settings'][$key][1] ?? '';
    }

    public static function groupName(string $group): string
    {
        return self::data()['groups'][$group][0] ?? $group;
    }

    /** '' when there is no description for this group. */
    public static function groupDescription(string $group): string
    {
        return self::data()['groups'][$group][1] ?? '';
    }

    /**
     * HTML for naming a setting inside a sentence on an administrator's page:
     * its plain-English name, with the key small and muted after it for whoever
     * is talking to support. Already escaped.
     */
    public static function mention(string $key): string
    {
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $name = self::name($key);
        if ($name === $key) {
            return '<code class="text-break">' . $esc($key) . '</code>';
        }
        return '&ldquo;' . $esc($name) . '&rdquo; <code class="small text-secondary text-break">' . $esc($key) . '</code>';
    }
}
