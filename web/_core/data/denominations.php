<?php
// Path: web/_core/data/denominations.php
/**
 * -----------------------------------------------------------------------------
 * The denominations a church can choose, and what each one offers (D-294)
 * -----------------------------------------------------------------------------
 * Plain data, read ONLY by Portal\Core\Denominations. Nothing here is added to
 * anybody's database by itself: choosing a denomination stores one word, and
 * each OFFER below needs its own tick box on Admin, Settings, Denomination.
 *
 * `status`
 *   'now'    offered on the page in this update (four answers, no more: D-294
 *            rules out a long list with nothing behind it).
 *   'later'  researched and kept here so the list is ready, but NOT shown and
 *            NOT accepted from a form until it has something real to offer.
 *
 * `worshipDay` is 1 to 7, Monday first (so Saturday is 6 and Sunday is 7), or
 * null for "varies". General knowledge, not linked to any outside service.
 *
 * `offers` are applied by Denominations::applyOffer(), which only ever ADDS what
 * is missing and never renames, re-orders, switches on or deletes anything:
 *   worshipDay        store the worship day for this organisation only
 *   attendanceTypes   attendance service types, matched by name or mark
 *   attendanceClasses the Sabbath School classes, through AttendanceClasses
 *   eventTypes        event types, matched by name or mark
 *
 * The Adventist names below match the ones migration 009 seeded, so an
 * organisation that already has them (the pilot) gets no near-duplicates.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

return [
    'none' => [
        'name'       => 'Not specified',
        'status'     => 'now',
        'worshipDay' => null,
        'about'      => 'Nothing is tailored. This is how the portal behaves until a choice is made.',
        'offers'     => [],
    ],

    'sda' => [
        'name'       => 'Seventh-day Adventist',
        'status'     => 'now',
        'worshipDay' => 6,
        'about'      => 'Saturday (the Sabbath) as the day of worship, with Sabbath School and the usual Adventist meetings.',
        // A start for the New Group form (small-groups/manage): a link the person must press (D-294).
        'groupTemplate' => [
            'label'       => 'Start from the Sabbath School class template',
            'groupType'   => 'sabbath-school',
            'description' => 'A Sabbath School class. Add the age group and the lesson it studies.',
        ],
        'offers'     => [
            'worshipDay' => [
                'label' => 'Use Saturday as our day of worship',
                'day'   => 6,
            ],
            'attendanceClasses' => [
                'label' => 'Add the Sabbath School classes to Attendance',
            ],
            'attendanceTypes' => [
                'label' => 'Add the usual Adventist attendance service types',
                'items' => [
                    ['name' => 'Family Worship',    'slug' => 'family-worship'],
                    ['name' => 'Afternoon Service', 'slug' => 'afternoon-service'],
                    ['name' => 'Prayer Meeting',    'slug' => 'prayer-meeting'],
                ],
            ],
            'eventTypes' => [
                'label' => 'Add the usual Adventist event types',
                'items' => [
                    ['name' => 'Sabbath School', 'slug' => 'sabbath-school'],
                    ['name' => 'Divine Service', 'slug' => 'divine-service'],
                    ['name' => 'Vespers',        'slug' => 'vespers'],
                ],
            ],
        ],
    ],

    'catholic' => [
        'name'       => 'Roman Catholic',
        'status'     => 'now',
        'worshipDay' => 7,
        'about'      => 'Sunday as the day of worship, with Mass (including the Saturday evening Vigil Mass).',
        'groupTemplate' => [
            'label'       => 'Start from the sacramental preparation group template',
            'groupType'   => 'other',
            'description' => 'A sacramental preparation group. Add the sacrament and the dates of its sessions.',
        ],
        'offers'     => [
            'worshipDay' => [
                'label' => 'Use Sunday as our day of worship',
                'day'   => 7,
            ],
            'attendanceTypes' => [
                'label' => 'Add the usual Catholic attendance service types',
                'items' => [
                    ['name' => 'Sunday Mass',           'slug' => 'sunday-mass'],
                    ['name' => 'Vigil Mass',            'slug' => 'vigil-mass'],
                    ['name' => 'Weekday Mass',          'slug' => 'weekday-mass'],
                    ['name' => 'Holy Day Mass',         'slug' => 'holy-day-mass'],
                    ['name' => "Children's Liturgy",    'slug' => 'childrens-liturgy'],
                ],
            ],
            'eventTypes' => [
                'label' => 'Add the usual Catholic event types',
                'items' => [
                    ['name' => 'Mass',       'slug' => 'mass'],
                    ['name' => 'Confession', 'slug' => 'confession'],
                    ['name' => 'Adoration',  'slug' => 'adoration'],
                    ['name' => 'Baptism',    'slug' => 'baptism'],
                ],
            ],
        ],
    ],

    'other' => [
        'name'       => 'Another church',
        'status'     => 'now',
        'worshipDay' => 7,
        'about'      => 'Sunday as the day of worship, with the portal\'s usual suggested service types.',
        'offers'     => [
            'worshipDay' => [
                'label' => 'Use Sunday as our day of worship',
                'day'   => 7,
            ],
            'attendanceTypes' => [
                'label' => 'Add the usual suggested attendance service types',
                'items' => [
                    ['name' => 'Morning Service',   'slug' => 'morning-service'],
                    ['name' => 'Evening Service',   'slug' => 'evening-service'],
                    ['name' => 'Communion Service', 'slug' => 'communion-service'],
                    ['name' => 'Prayer Meeting',    'slug' => 'prayer-meeting'],
                    ['name' => 'Bible Study',       'slug' => 'bible-study'],
                    ['name' => 'Youth Meeting',     'slug' => 'youth-meeting'],
                    ['name' => "Children's Service", 'slug' => 'childrens-service'],
                ],
            ],
        ],
    ],

    // ── Researched, kept ready, NOT offered yet (no service behind them) ──
    'anglican'        => ['name' => 'Anglican / Church of England', 'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'methodist'       => ['name' => 'Methodist',                    'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'presbyterian'    => ['name' => 'Presbyterian / Reformed',      'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'lutheran'        => ['name' => 'Lutheran',                     'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'orthodox'        => ['name' => 'Eastern Orthodox',             'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'baptist'         => ['name' => 'Baptist',                      'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'pentecostal'     => ['name' => 'Pentecostal / Assemblies of God', 'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'salvation-army'  => ['name' => 'Salvation Army',               'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
    'quaker'          => ['name' => 'Quaker',                       'status' => 'later', 'worshipDay' => 7, 'about' => '', 'offers' => []],
];
