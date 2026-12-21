<?php
// Path: _core/apps/photos.php
declare(strict_types=1);
return [
    'slug'        => 'photos',
    'name'        => 'Photos',
    'description' => 'Photo albums.',
    'icon'        => 'fa-solid fa-images',
    'color'       => '#db2777',
    'category'    => 'media',
    'industries'  => ['church', 'school', 'nonprofit', 'community', 'events'],
    'route'       => 'photos',
    'settingKey'  => 'photos.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
