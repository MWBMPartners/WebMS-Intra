<?php
// Path: _core/apps/google-meet.php
/**
 * The Google Meet app card: a placeholder. It is marked "coming soon", so it
 * shows on Admin, Apps with that label and can never be switched on until it
 * is built (see the 'comingSoon' key in AppRegistry).
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */
declare(strict_types=1);
return [
    'slug'        => 'google-meet',
    'name'        => 'Google Meet',
    'description' => 'Add a Google Meet video meeting to a calendar event, made in the Google account of the person who presses the button.',
    'icon'        => 'fa-brands fa-google',
    'color'       => '#00832d',
    'category'    => 'integrations',
    'industries'  => ['church', 'school', 'nonprofit', 'small-business', 'events'],
    'route'       => 'admin/integrations/google-meet',
    'settingKey'  => 'google-meet.enabled',
    'isCore'      => false,
    'comingSoon'  => true,
    'version'     => '0.0.0',
];
