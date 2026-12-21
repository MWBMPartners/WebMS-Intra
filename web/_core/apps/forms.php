<?php
// Path: _core/apps/forms.php
declare(strict_types=1);
return [
    'slug'        => 'forms',
    'name'        => 'Forms Builder',
    'description' => 'Fill in forms your organisation has published.',
    'icon'        => 'fa-solid fa-clipboard-list',
    'color'       => '#0ea5e9',
    'category'    => 'productivity',
    'industries'  => [],            // visible to every industry (generic engine)
    'route'       => 'forms',
    'settingKey'  => 'forms.enabled',
    'isCore'      => false,
    'version'     => '1.0.0',
];
