<?php
// Path: _core/apps/teams.php
/**
 * The Microsoft Teams app card: online meetings for calendar events, each
 * made in the Microsoft account of the person who presses the button. It
 * reuses the Microsoft app registered for "Sign in with Microsoft".
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */
declare(strict_types=1);
return [
    'slug'        => 'teams',
    'name'        => 'Microsoft Teams',
    'description' => 'Add a Microsoft Teams meeting to a calendar event. Each person connects their own Microsoft account once; the meeting is made in their account.',
    'icon'        => 'fa-brands fa-microsoft',
    'color'       => '#5b5fc7',
    'category'    => 'integrations',
    'industries'  => ['church', 'school', 'nonprofit', 'small-business', 'events'],
    'route'       => 'admin/integrations/teams',
    'settingKey'  => 'teams.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
