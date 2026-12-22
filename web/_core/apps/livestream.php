<?php
// Path: _core/apps/livestream.php
declare(strict_types=1);
return [
    'slug'        => 'livestream',
    'name'        => 'Livestream',
    'description' => 'Watch services live.',
    'icon'        => 'fa-solid fa-tower-broadcast',
    'color'       => '#ef4444',
    'category'    => 'communications',
    'industries'  => ['church', 'school', 'events', 'broadcasting'],
    'route'       => 'live',
    'settingKey'  => 'livestream.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
