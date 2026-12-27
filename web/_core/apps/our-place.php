<?php
// Path: _core/apps/our-place.php
declare(strict_types=1);
return [
    'slug'        => 'our-place',
    'name'        => 'Our place in the church',
    'description' => 'Shows which union and conference this organisation belongs to. An administrator has to choose it first, at Admin, Integrations.',
    'icon'        => 'fa-solid fa-sitemap',
    'color'       => '#0f766e',
    'category'    => 'content',
    'industries'  => ['church'],
    'route'       => 'our-place',
    'settingKey'  => 'our-place.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
