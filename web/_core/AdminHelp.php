<?php
// Path: web/_core/AdminHelp.php
/**
 * -----------------------------------------------------------------------------
 * "Help for this page" on admin pages 🛟
 * -----------------------------------------------------------------------------
 * The ONE place that says which in-app administrator guide explains an admin
 * page. `header.php` asks `linkFor()` and prints a small link beside the
 * breadcrumb, for administrators only, on any address starting `admin/`.
 *
 * It points at a whole GUIDE, never at a place inside one: guides are written
 * in prose and change often, so a link to a heading would go stale quietly.
 * An admin page with no row below gets the general administrator guide, never
 * no link and never a guide that does not exist. Every guide named here is
 * checked to be a real help page by `tools/admin-help-selftest.php`.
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

final class AdminHelp
{
    /** The guide for an admin page that has no row of its own below. */
    public const GENERAL = 'help/admin';

    /** Second part of the address (admin/<this>/...) => the guide that covers it. */
    public const GUIDES = [
        'users'            => 'help/admin-people-and-roles',
        'roles'            => 'help/admin-people-and-roles',
        'groups'           => 'help/admin-people-and-roles',
        'departments'      => 'help/admin-people-and-roles',
        'erasure'          => 'help/admin-privacy',
        'safeguarding'     => 'help/admin-privacy',
        'settings'         => 'help/admin-settings',
        'apps'             => 'help/admin-apps',
        'sites'            => 'help/admin-branding',
        'public-website'   => 'help/admin-branding',
        'integrations'     => 'help/admin-integrations',
        'email-templates'  => 'help/admin-integrations',
        'sms'              => 'help/admin-integrations',
        'transcription'    => 'help/admin-integrations',
        'translation'      => 'help/admin-integrations',
        'exchange-rates'   => 'help/admin-integrations',
        'captcha'          => 'help/admin-sign-in',
        'ai-assist'        => 'help/admin-integrations',
        'activity'         => 'help/admin-safety',
        'audit'            => 'help/admin-safety',
        'errors'           => 'help/admin-safety',
        'check'            => 'help/admin-safety',
        'maintenance'      => 'help/admin-running-the-portal',
        'migrations'       => 'help/admin-running-the-portal',
        'upgrade'          => 'help/admin-running-the-portal',
        'scheduled-jobs'   => 'help/admin-running-the-portal',
        'system-info'      => 'help/admin-running-the-portal',
        'release-notes'    => 'help/admin-running-the-portal',
        'calendar'         => 'help/calendar',
    ];

    /**
     * The guide address for an admin page, or null when the address is not an
     * admin page (so nothing is drawn).
     */
    public static function guideFor(string $route): ?string
    {
        $route = trim($route, '/');
        if ($route === 'admin' || strncmp($route, 'admin/', 6) !== 0) {
            return $route === 'admin' ? self::GENERAL : null;
        }
        $second = explode('/', $route)[1] ?? '';
        return self::GUIDES[$second] ?? self::GENERAL;
    }
}
