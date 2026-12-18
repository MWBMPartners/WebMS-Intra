<?php
// Path: _core/apps/chat-alerts.php
/**
 * The Chat alerts app card: short notices posted into a Microsoft Teams, Slack
 * or Google Chat channel (new event, prayer request shared, expense claim
 * waiting, and so on). Fixed words, counts and a link only. Ships OFF.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */
declare(strict_types=1);
return [
    'slug'        => 'chat-alerts',
    'name'        => 'Chat alerts',
    'description' => 'Post short notices into a Microsoft Teams, Slack or Google Chat channel when something happens, such as a new event or a claim waiting. No names or personal details are ever sent.',
    'icon'        => 'fa-solid fa-comment-dots',
    'color'       => '#0d6efd',
    'category'    => 'integrations',
    'industries'  => ['church', 'school', 'nonprofit', 'small-business', 'events'],
    'route'       => 'admin/integrations/chat-alerts',
    'settingKey'  => 'chatAlerts.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
