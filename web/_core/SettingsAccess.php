<?php
/**
 * web/_core/SettingsAccess.php
 *
 * Who may open which page of the Settings area (#1240, step 2). The ONE place
 * that is decided: the Settings page, its menu and search, the save handler
 * and the link in the top menu all ask here.
 *
 * An administrator of the organisation that is open may open every page. So
 * may a page be HANDED to roles or to named people, but only the pages in
 * CAPABILITY below; passwords and signing in, privacy and Advanced are not
 * among them and cannot be.
 *
 * Being handed a page is not being an administrator. It opens that page, and
 * on it only the settings in SettingSchema::delegableKeys(), saved as this
 * organisation's own answer. It never reaches a row belonging to the whole
 * installation, the raw editor, or any other page.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved
 * @version   See web/_core/version.php
 */

declare(strict_types=1);

namespace Portal\Core;

final class SettingsAccess
{
    /** The pages that can be handed out, and the capability each is. */
    public const CAPABILITY = [
        'church'           => Capabilities::SETTINGS_CHURCH,
        'calendar'         => Capabilities::SETTINGS_CALENDAR,
        'communication'    => Capabilities::SETTINGS_COMMUNICATION,
        'app-visitors'     => Capabilities::SETTINGS_VISITORS,
        'app-small-groups' => Capabilities::SETTINGS_SMALL_GROUPS,
        'app-recordings'   => Capabilities::SETTINGS_RECORDINGS,
        'app-worship'      => Capabilities::SETTINGS_WORSHIP,
    ];

    /**
     * The pages the signed-in person has been handed, in menu order. Empty
     * for a visitor. For an administrator this is every page that can be
     * handed out, but an administrator should be asked App::isAdmin() first:
     * they also have the pages that cannot.
     *
     * A fault reading the answer is "none". Nothing is opened on a doubt, and
     * the top menu asks this on every page, where throwing would take the
     * whole page down.
     *
     * @return list<string>
     */
    public static function handedToViewer(): array
    {
        static $memo = [];
        if (App::user() === null) {
            return [];
        }
        $cacheKey = (string) ($_SESSION['user_id'] ?? 0) . ':' . (string) Site::id();
        if (isset($memo[$cacheKey]) === true) {
            return $memo[$cacheKey];
        }
        $slugs = [];
        if (App::isAdmin() === false && Capabilities::anyHandedOut(App::db(), Site::id()) === false) {
            return $memo[$cacheKey] = [];
        }
        foreach (self::CAPABILITY as $slug => $capability) {
            try {
                if (App::can($capability) === true) {
                    $slugs[] = $slug;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $memo[$cacheKey] = $slugs;
    }

    /** May the signed-in person open this page of Settings? */
    public static function mayOpen(string $slug): bool
    {
        if (App::isAdmin() === true) {
            return true;
        }
        return in_array($slug, self::handedToViewer(), true) === true;
    }

    /**
     * May the signed-in person save this organisation's own answer to this
     * setting, from this page, even where the organisation has no answer of
     * its own yet? Only for a setting on the page's hand-out list, and only
     * for somebody who may open the page.
     *
     * Administrators get the same answer as the people they can hand the page
     * to, which is the point: "Administrators (always)" would otherwise be
     * untrue for an organisation's own administrator.
     */
    public static function mayAnswer(string $slug, string $key): bool
    {
        return in_array($key, SettingSchema::delegableKeys($slug), true) === true
            && self::mayOpen($slug) === true;
    }
}
