<?php
// Path: _core/apps/noticeboard.php
declare(strict_types=1);
return [
    'slug'        => 'noticeboard',
    'name'        => 'Noticeboard',
    'description' => 'The poster wall: see what is on, and add posters where you are allowed.',
    'icon'        => 'fa-solid fa-thumbtack',
    'color'       => '#caa063',
    'category'    => 'communications',
    'industries'  => ['church', 'community', 'school', 'nonprofit', 'small-business'],
    'route'       => 'noticeboard',
    'settingKey'  => 'noticeboard.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
