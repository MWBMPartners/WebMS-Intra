<?php
// Path: web/_core/data/attendance-class-defaults.php
/**
 * -----------------------------------------------------------------------------
 * The Seventh-day Adventist Sabbath School classes offered as defaults (D-295)
 * -----------------------------------------------------------------------------
 * Plain data, read ONLY by Portal\Core\AttendanceClasses (missingDefaults() and
 * addDefaults()). Nothing here is added to anybody's database by itself: an
 * administrator of an Adventist organisation presses a button, sees what is
 * already there and what would be added, and presses again.
 *
 * WHY THE MARKS (`slug`) LOOK LIKE THEY DO: they are the marks migration 009
 * gave the same classes (`ss-babies` ... `ss-baptismal`), so an organisation
 * that already holds them (the pilot did) is recognised and gets no duplicate.
 *
 * NO AGES are written into any description on purpose. The church is replacing
 * these courses (from 2025 to 2028) with different names and age bands, so an
 * age written here would soon be untrue; the names are editable for the same
 * reason.
 *
 * `ageGroup` is children, youth or adult. `who` names the three optional counts
 * a class may be split into; the words are chosen per class by
 * AttendanceClasses::whoLabel(), and these are the plain defaults.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

return [
    // The type the classes sit under. Created only when the organisation has none.
    'parent' => [
        'name'        => 'Sabbath School',
        'slug'        => 'sabbath-school',
        'shortCode'   => 'SS',
        'description' => 'Weekly Sabbath School classes',
        'sortOrder'   => 1,
    ],

    'classes' => [
        ['name' => 'Babies',                  'slug' => 'ss-babies',         'ageGroup' => 'children', 'sortOrder' => 1],
        ['name' => 'Beginner',                'slug' => 'ss-beginner',       'ageGroup' => 'children', 'sortOrder' => 2],
        ['name' => 'Kindergarten',            'slug' => 'ss-kindergarten',   'ageGroup' => 'children', 'sortOrder' => 3],
        ['name' => 'Primary',                 'slug' => 'ss-primary',        'ageGroup' => 'children', 'sortOrder' => 4],
        ['name' => 'PowerPoints',             'slug' => 'ss-powerpoints',    'ageGroup' => 'children', 'sortOrder' => 5],
        ['name' => 'RealTime Faith',          'slug' => 'ss-realtime-faith', 'ageGroup' => 'children', 'sortOrder' => 6],
        ['name' => 'Cornerstone Connections', 'slug' => 'ss-cornerstone',    'ageGroup' => 'youth',    'sortOrder' => 7],
        ['name' => 'Youth / Young Adult',     'slug' => 'ss-youth',          'ageGroup' => 'youth',    'sortOrder' => 8],
        ['name' => 'Adult',                   'slug' => 'ss-adult',          'ageGroup' => 'adult',    'sortOrder' => 9],
        ['name' => 'Baptismal Class',         'slug' => 'ss-baptismal',      'ageGroup' => 'adult',    'sortOrder' => 10],
    ],

    // The optional "who was counted" split, switched on per class.
    'who' => [
        'members' => ['label' => 'Class members',        'childrenLabel' => 'Children'],
        'leaders' => ['label' => 'Teachers or leaders'],
        'helpers' => ['label' => 'Parents or helpers'],
    ],
];
