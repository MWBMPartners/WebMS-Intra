<?php
// Path: _core/data/settings-labels.php
/**
 * -----------------------------------------------------------------------------
 * Plain-English names for settings 🏷️
 * -----------------------------------------------------------------------------
 * What the Settings page calls each group and each setting, with one sentence
 * saying what it does. Read through Portal\Core\SettingLabels and nothing else.
 *
 * WHY THIS IS A FILE AND NOT A DATABASE COLUMN: the words belong to the code
 * that reads the setting, and change with it. A column would need a migration
 * for every reworded sentence, and an installation could end up describing a
 * setting as it behaved two versions ago.
 *
 * RULES FOR ADDING ONE
 *   - Every key the install script seeds needs a line here, and every line here
 *     needs a seeded key: tools/audit-checks/check_settings_labelled.py fails
 *     both ways.
 *   - Read the code that uses the key before writing the sentence. Give the
 *     unit (pence, days, minutes, bytes) and say what 0 means where 0 is
 *     special. A wrong description is worse than none.
 *   - A key that nothing reads says so ($unused below), so nobody spends an
 *     afternoon changing a switch that is not connected to anything.
 *   - Audience: a church administrator with no technical knowledge. UK English.
 *
 * @package   Portal
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved
 * @version   See web/_core/version.php
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$unused = ' The portal does not use this at present, so changing it has no effect.';

// 📚 Group headings, by the part of the key before the first full stop.
$groups = [
    'activityLog'     => ['Activity log housekeeping', 'Bookkeeping for tidying older activity records.'],
    'ai_assist'       => ['AI Assist', 'The optional AI writing helper: which company it uses and how much it may be used.'],
    'announcements'   => ['Announcements', 'The announcements app.'],
    'api'             => ['Connections for other software (API)', 'Which parts of the portal other programs may use, and how often.'],
    'approvals'       => ['Approvals', 'The approvals app.'],
    'assets'          => ['Equipment and assets', 'The equipment register, loans, labels and reminders.'],
    'attend'          => ['Anonymous check-in', 'Check-in counts for events, and how long attendance details are kept.'],
    'attendance'      => ['Attendance', 'The attendance app.'],
    'audit'           => ['Activity log', 'How long the record of who did what is kept.'],
    'auth'            => ['Signing in and passwords', 'Password rules, sign-in services, two-step sign-in and robot checks.'],
    'backup'          => ['Backups', 'Scheduled backups and copies kept away from this server.'],
    'branding'        => ['Branding', 'How much of the software maker\'s branding is shown.'],
    'calendar'        => ['Calendar and events', 'The calendar, repeating events and events suggested by visitors.'],
    'capabilities'    => ['Roles and permissions', 'Which permissions only the whole installation may change.'],
    'care'            => ['Care register', 'The pastoral care app.'],
    'cfstream'        => ['Video hosting (Cloudflare Stream)', 'Uploading and playing event videos through Cloudflare Stream.'],
    'chat'            => ['Livestream chat', 'The chat box shown beside a livestream.'],
    'directorysync'   => ['Nightly directory sync', 'The secret key the hosting company\'s scheduler uses to start the nightly directory sync.'],
    'fileLinks'       => ['Linked files', 'Linking OneDrive, SharePoint and Google Drive files into Documents.'],
    'directory'       => ['Member directory', 'The member directory app.'],
    'discipleship'    => ['Discipleship', 'The discipleship pathways app.'],
    'display'         => ['Dates and times', 'How dates and times are written on screen.'],
    'documents'       => ['Documents', 'The shared documents app.'],
    'errors'          => ['Error log', 'How long records of technical faults are kept.'],
    'events'          => ['Event registrations', 'How long the details people give when registering for events are kept.'],
    'exchangeRates'   => ['Exchange rates', 'Fetching currency exchange rates.'],
    'expenses'        => ['Expense claims', 'Expense claims, approvals and reminders.'],
    'features'        => ['Older feature switches', 'Switches kept from earlier versions.'],
    'feeds'           => ['Calendars from elsewhere', 'Importing events from other calendars.'],
    'forms'           => ['Forms', 'The forms app.'],
    'geo'             => ['Maps and addresses', 'Looking up addresses on a map.'],
    'giving'          => ['Giving', 'Donations, statements and how long donor records are kept.'],
    'hymns'           => ['Hymn search', 'Looking up hymns from an online hymn service.'],
    'i18n'            => ['Languages', 'The languages the portal is shown in.'],
    'invites'         => ['Invitations', 'Inviting people to create an account.'],
    'kids'            => ['Children\'s check-in', 'The children\'s check-in app.'],
    'leadership'      => ['Leadership', 'The leadership roster app.'],
    'livestream'      => ['Livestream', 'The livestream app.'],
    'mail'            => ['Sending e-mail', 'How the portal sends e-mail, and what happens when a message cannot go.'],
    'maintenance'     => ['Scheduled maintenance', 'The key that lets your host run the portal\'s housekeeping jobs.'],
    'milestones'      => ['Milestones', 'Birthdays, anniversaries and the summary e-mail about them.'],
    'monitoring'      => ['Fault monitoring', 'Sending reports of technical faults to a monitoring service.'],
    'multisite'       => ['More than one organisation', 'Running several organisations on one portal.'],
    'newsletter'      => ['Newsletter', 'The newsletter app.'],
    'noticeboard'     => ['Noticeboard', 'The noticeboard app and its foyer screen.'],
    'notifications'   => ['Notifications', 'Summaries and messages sent to members.'],
    'offboarding'     => ['Leavers', 'What happens when somebody leaves.'],
    'org'             => ['Your organisation', 'Your organisation\'s address, location and currency.'],
    'payments'        => ['Online payments', 'Taking payments through Stripe, PayPal or GoCardless.'],
    'photos'          => ['Photos', 'The photo albums app.'],
    'portal'          => ['The portal as a whole', 'Security, alerts, upgrades, quiet hours and other portal-wide choices.'],
    'praise'          => ['Praise reports', 'The praise reports app.'],
    'prayer-requests' => ['Prayer requests', 'The prayer requests app.'],
    'preachingplan'   => ['Preaching plan', 'The preaching plan, which is now part of the calendar.'],
    'privacy'         => ['Privacy and personal data', 'Your privacy notice, how long personal data is kept and what may be shared.'],
    'product'         => ['Product name', 'What this software calls itself.'],
    'projects'        => ['Projects', 'The projects and fundraising targets app.'],
    'public'          => ['Public website', 'What your public website may show from the portal.'],
    'public_landing'  => ['Public event pages', 'Extras shown on an event\'s public page.'],
    'push'            => ['Push notifications', 'Notifications sent to members\' phones and browsers.'],
    'reading_plans'   => ['Reading plans', 'The reading plans app.'],
    'recordings'      => ['Recordings', 'Audio recordings and the podcast feed.'],
    'reminders'       => ['Event reminders', 'Reminders sent before events.'],
    'reports'         => ['Reports', 'The report builder.'],
    'resources'       => ['Room and resource booking', 'Booking rooms and shared equipment.'],
    'rota'            => ['Duty rota', 'The rota, its reminders and swaps between people.'],
    'safeguarding'    => ['Safeguarding', 'DBS (criminal record check) reminders and rules.'],
    'salvation'       => ['Decision cards', 'The app for recording decisions for Christ.'],
    'service_plans'   => ['Service plans', 'Orders of service.'],
    'churchlist'      => ['Church organisation list', 'The Adventist church\'s published list of its organisations; set at Admin, Integrations, Adventist church organisation list.'],
    'our-place'        => ['Our place in the church', 'The members\' page showing where this organisation belongs.'],
    'litcal'          => ['Catholic liturgical calendar', 'The days of the Catholic year, from the Liturgical Calendar API; set at Admin, Calendar, Catholic liturgical calendar.'],
    'site'            => ['Website identity', 'The portal\'s name, logo, footer and whether search engines may list it.'],
    'small-groups'    => ['Small groups', 'The small groups app.'],
    'sms'             => ['Text messages', 'Sending SMS text messages.'],
    'tasks'           => ['Tasks', 'The tasks app and its reminders.'],
    'transcription'   => ['Transcription', 'Turning recordings into written text.'],
    'translation'     => ['Translation', 'Translating the organisation\'s own published words for members.'],
    'ukgov'           => ['UK government services', 'Asking UK government services (bank holidays, GOV.UK, Ordnance Survey); set at Admin, Integrations, UK government services.'],
    'user_reminders'  => ['Member reminders', 'The daily job that reminds members about tasks, rotas and similar things.'],
    'venues'          => ['Venues', 'Buildings you hire or use, their agreements, invoices and reminders.'],
    'visitors'        => ['Visitors', 'Recording and following up first-time visitors.'],
    'w3w'             => ['what3words', 'Looking up what3words location addresses.'],
    'webhooks'        => ['Messages to other systems (webhooks)', 'Telling other systems when something happens in the portal.'],
    'workflows'       => ['Approval workflows', 'Multi-step approval of things such as announcements.'],
    'worship'         => ['Worship presentation', 'Song words on screen during a service.'],
    'zoom'            => ['Zoom', 'Creating Zoom meetings for events.'],
    'api-docs'        => ['API documentation', 'The page that explains how to use the portal\'s API, and who may read it.'],
    'teams'           => ['Microsoft Teams', 'Creating Microsoft Teams meetings for events, in the account of the person who presses the button.'],
    'chatAlerts'      => ['Chat alerts', 'Posting short notices into a Teams, Slack or Google Chat channel.'],
    'whatsapp'        => ['WhatsApp public messages', 'Public messages for a WhatsApp community or channel, which a person approves and then copies by hand.'],
];

$s = [];

// 🔁 FAMILIES. Most apps have the same four settings: on/off, the name in the
//    menu, its icon and its colour. They are written once here, for a list of
//    apps given by hand, so only keys that are really seeded get a label.
$appNames = [
    'api-docs' => 'API documentation', 'ai_assist' => 'AI Assist', 'announcements' => 'Announcements', 'approvals' => 'Approvals',
    'assets' => 'Equipment and assets', 'attendance' => 'Attendance', 'calendar' => 'Calendar',
    'care' => 'Care register', 'cfstream' => 'Video hosting (Cloudflare Stream)', 'chat' => 'Livestream chat',
    'directory' => 'Member directory', 'discipleship' => 'Discipleship', 'documents' => 'Documents',
    'expenses' => 'Expense claims', 'forms' => 'Forms', 'giving' => 'Giving', 'invites' => 'Invitations',
    'kids' => 'Children\'s check-in', 'leadership' => 'Leadership', 'livestream' => 'Livestream',
    'milestones' => 'Milestones', 'monitoring' => 'Fault monitoring', 'newsletter' => 'Newsletter',
    'noticeboard' => 'Noticeboard', 'offboarding' => 'Leavers', 'payments' => 'Online payments',
    'photos' => 'Photos', 'praise' => 'Praise reports', 'prayer-requests' => 'Prayer requests',
    'projects' => 'Projects', 'push' => 'Push notifications', 'reading_plans' => 'Reading plans',
    'recordings' => 'Recordings', 'reminders' => 'Event reminders', 'reports' => 'Reports',
    'resources' => 'Room and resource booking', 'rota' => 'Duty rota', 'salvation' => 'Decision cards',
    'service_plans' => 'Service plans', 'small-groups' => 'Small groups', 'sms' => 'Text messages',
    'tasks' => 'Tasks', 'transcription' => 'Transcription', 'translation' => 'Translation',
    'ukgov' => 'UK government services', 'user_reminders' => 'Member reminders', 'venues' => 'Venues', 'visitors' => 'Visitors',
    'w3w' => 'what3words', 'webhooks' => 'Webhooks', 'workflows' => 'Approval workflows',
    'worship' => 'Worship presentation', 'zoom' => 'Zoom', 'teams' => 'Microsoft Teams', 'chatAlerts' => 'Chat alerts',
];

$s['churchlist.adventist.enabled'] = ['Church list: on for this organisation', 'Whether this organisation has switched the Adventist church organisation list on (1 is on, 0 is off); changed at Admin, Integrations.'];
$s['churchlist.adventist.withheld'] = ['Church list: withheld', 'Whether whoever runs this installation has withheld the list from every organisation (1 is withheld, 0 is not); changed at Admin, Integrations.'];
$s['litcal.catholic.withheld'] = ['Catholic calendar: withheld', 'Whether whoever runs this installation has withheld it from every organisation (1 is withheld, 0 is not); changed at Admin, Calendar.'];
$s['our-place.enabled'] = ['Our place in the church: switched on', 'Whether the members\' page is available at all. It still shows nothing until an administrator has chosen and agreed to show it.'];

$switchable = 'ai_assist api-docs announcements approvals assets attendance calendar care cfstream chat directory discipleship'
    . ' documents expenses forms giving invites kids leadership livestream milestones monitoring newsletter'
    . ' noticeboard offboarding payments photos praise prayer-requests projects push reading_plans recordings'
    . ' reminders reports resources rota salvation service_plans small-groups sms tasks transcription translation'
    . ' user_reminders venues visitors w3w webhooks workflows worship zoom teams chatAlerts';
foreach (explode(' ', $switchable) as $app) {
    $s[$app . '.enabled'] = [$appNames[$app] . ': switched on', 'Whether ' . $appNames[$app] . ' is switched on.'];
}

$named = 'ai_assist announcements approvals attendance calendar care directory discipleship documents expenses giving'
    . ' invites leadership livestream milestones newsletter noticeboard offboarding payments photos praise projects'
    . ' reading_plans recordings resources rota service_plans small-groups sms tasks transcription translation visitors zoom teams chatAlerts';
foreach (explode(' ', $named) as $app) {
    $s[$app . '.displayName'] = [$appNames[$app] . ': name in the menu', 'The name people see for this app in the menu and on the dashboard.'];
    $s[$app . '.displayIcon'] = [$appNames[$app] . ': icon', 'The small picture shown beside this app\'s name, written as a Font Awesome icon name.'];
}

foreach (explode(' ', 'announcements attendance calendar discipleship documents expenses leadership noticeboard small-groups tasks') as $app) {
    $s[$app . '.brandColor'] = [$appNames[$app] . ': colour', 'The accent colour used for this app, written as a web colour code such as #0d6efd.'];
}

// 🔑 Keys a host's scheduler puts in the address of a scheduled job.
foreach ([
    'assets.cron_token'         => 'equipment reminders',
    'discipleship.cron_token'   => 'discipleship progress',
    'feeds.cron_token'          => 'imported calendars',
    'giving.cron_token'         => 'giving statements',
    'push.cron_token'           => 'push notifications',
    'reminders.cron_token'      => 'event reminders',
    'user_reminders.cron_token' => 'member reminders',
    'venues.cron_token'         => 'venue reminders',
    'webhooks.cron_token'       => 'webhook retries',
    'directorysync.cron_token'  => 'the nightly directory sync',
    'workflows.cron_token'      => 'approval workflow reminders',
] as $key => $job) {
    $s[$key] = ['Scheduled job key: ' . $job, 'A secret your host\'s scheduler must include when it runs the job for ' . $job . '.'];
}

// 🔌 One switch per thing another program may do through the API.
$apiAreas = [
    'announcements'   => ['announcements', ['create' => 'create', 'delete' => 'delete', 'list' => 'read the list of', 'update' => 'change']],
    'assets'          => ['equipment', ['create' => 'add', 'delete' => 'delete', 'detail' => 'read one item of', 'list' => 'read the list of', 'qr' => 'get QR codes for', 'stocktake-scan' => 'record stocktake scans of', 'update' => 'change']],
    'attendance'      => ['attendance records', ['create' => 'add', 'delete' => 'delete', 'list' => 'read', 'update' => 'change']],
    'calendar'        => ['event pages', ['hub-resources' => 'read the files attached to', 'hub-videos' => 'read the videos attached to']],
    'documents'       => ['documents', ['create' => 'upload', 'delete' => 'delete', 'list' => 'read the list of', 'update' => 'change']],
    'events'          => ['events', ['create' => 'create', 'delete' => 'delete', 'detail' => 'read the details of', 'list' => 'read the list of', 'update' => 'change']],
    'expenses'        => ['expense claims', ['create' => 'submit', 'delete' => 'delete', 'list' => 'read the list of']],
    'leadership'      => ['leadership roles', ['assign' => 'give people', 'list' => 'read the list of', 'unassign' => 'remove people from']],
    'livechat'        => ['livestream chat', ['list' => 'read messages in', 'moderate' => 'moderate', 'prompt-publish' => 'publish prompts in', 'prompts' => 'read prompts in', 'send' => 'send messages to']],
    'livestream'      => ['the livestream', ['ping' => 'count viewers of']],
    'noticeboard'     => ['the noticeboard', ['list' => 'read posters on', 'qr' => 'get QR codes for', 'save' => 'save changes to', 'count' => 'count looks at notices on', 'upload' => 'upload posters to']],
    'prayer-requests' => ['prayer requests', ['create' => 'submit', 'list' => 'read the list of', 'moderate' => 'moderate']],
    'push'            => ['push notifications', ['subscribe' => 'sign a device up for', 'unsubscribe' => 'sign a device out of']],
    'service-plans'   => ['service plans', ['hymn-search' => 'search for hymns for']],
    'tasks'           => ['tasks', ['complete' => 'mark as done', 'create' => 'create', 'delete' => 'delete', 'list' => 'read the list of']],
    'tours'           => ['guided tours', ['active' => 'check for', 'complete' => 'record the end of']],
    'translation'     => ['translations', ['content' => 'request']],
    'users'           => ['user accounts', ['create' => 'create', 'list' => 'read the list of', 'suggest' => 'suggest names from', 'update' => 'change']],
    'venues'          => ['venues', ['availability' => 'read the availability of', 'check' => 'check bookings of']],
    'worship'         => ['the worship screen', ['advance' => 'move on the slides on', 'state' => 'read what is showing on']],
];
foreach ($apiAreas as $area => [$thing, $actions]) {
    foreach ($actions as $action => $verb) {
        $s['api.' . $area . '.' . $action . '.enabled'] = [
            'API: ' . $verb . ' ' . $thing,
            'Whether the portal answers this kind of request (' . $verb . ' ' . $thing . ') from the portal\'s own pages or from other software.',
        ];
    }
}

// 📋 Everything else, one line each, in key order.
$s += [
    'activityLog.cleanedThrough' => ['Activity log tidy-up position', 'How far the tidy-up of older activity records has got; the portal looks after this itself.'],

    'ai_assist.anthropic.apiKey' => ['Anthropic key', 'The secret key for using Anthropic (Claude) as the AI service.'],
    'ai_assist.anthropic.model'  => ['Anthropic model', 'Which Anthropic model AI Assist uses.'],
    'ai_assist.audience'         => ['Who the writing is for', 'A word or two describing the usual readers, which AI Assist passes to the AI service.'],
    'ai_assist.local.baseUrl'    => ['Local AI server address', 'The web address of your own AI server, if you run one.'],
    'ai_assist.local.model'      => ['Local AI model', 'Which model to use on your own AI server.'],
    'ai_assist.monthCapPence'    => ['Monthly spending limit', 'The most AI Assist may cost in a month, in pence (or the hundredths of your currency), so 5000 is 50.00.'],
    'ai_assist.openai.apiKey'    => ['OpenAI key', 'The secret key for using OpenAI as the AI service.'],
    'ai_assist.openai.model'     => ['OpenAI model', 'Which OpenAI model AI Assist uses.'],
    'ai_assist.provider'         => ['AI service', 'Which company or server AI Assist uses.'],
    'ai_assist.userDailyCap'     => ['Daily limit per person', 'The most requests one person may make to AI Assist in a day.'],

    'api.docs.local_assets_only'        => ['API guide: use files on this server only', 'When on, the API guide page loads its display files from this server and not from the internet.'],
    'api.keys.rotationGraceHours'       => ['Old API key grace period', 'How many hours an old API key keeps working after it has been replaced.'],
    'api.rateLimit.perKey.maxRequests'  => ['API requests allowed per key', 'How many requests one API key may make within the time window below.'],
    'api.rateLimit.perKey.windowMinutes' => ['API request time window', 'The length, in minutes, of the window in which an API key\'s requests are counted.'],

    'assets.digital_link_enabled'           => ['GS1 Digital Link addresses', 'Whether a scanned GS1 Digital Link (a standard product web address) opens the matching item.'],
    'assets.found_report_retention_days'    => ['Keep "I found this" reports for', 'How many days reports from people who found a lost item are kept.'],
    'assets.gepir_endpoint'                 => ['Barcode registry address', 'The web address of the GS1 service used to check a barcode\'s owner.'],
    'assets.gepir_verify_enabled'           => ['Check barcodes against GS1', 'Whether barcodes may be checked against the GS1 registry.'],
    'assets.kiosk_auto_checkout'            => ['Kiosk: start again when idle', 'Whether the self-service kiosk shows a countdown and starts its screen again when nobody is using it. It does not check equipment out or in.'],
    'assets.kiosk_enabled'                  => ['Self-service kiosk', 'Whether the equipment self-service kiosk screen can be used.'],
    'assets.kiosk_idle_timeout_seconds'     => ['Kiosk idle time', 'How many seconds the kiosk waits with nobody using it before it resets.'],
    'assets.license_seat_block'             => ['Stop over-allocating licences', '1 refuses to give out more seats on a software licence than it has; 0 allows it.'],
    'assets.maxFileSize'                    => ['Largest equipment file', 'The largest file that may be attached to an item, in bytes (10485760 is 10 MB).'],
    'assets.public_page_enabled'            => ['Public page for item labels', 'Whether somebody who scans an item\'s label without signing in sees a public page for it.'],
    'assets.reminder_lead_days_insurance'   => ['Insurance reminder notice', 'How many days before an item\'s insurance runs out to send a reminder.'],
    'assets.reminder_lead_days_maintenance' => ['Maintenance reminder notice', 'How many days before an item is due for maintenance to send a reminder.'],
    'assets.reminder_lead_days_warranty'    => ['Warranty reminder notice', 'How many days before an item\'s warranty ends to send a reminder.'],
    'assets.reminders_enabled'              => ['Equipment reminders', 'Whether reminders about equipment are sent (1 is on, 0 is off).'],
    'assets.scan_log_retention_days'        => ['Keep label scan records for', 'How many days the record of who scanned an item\'s label is kept.'],

    'attend.anonCounts.visibleTo'   => ['Who sees anonymous check-in counts', 'Which people are shown the counts from anonymous check-in.'],
    'attend.detailRetentionDays'    => ['Keep attendance details for', 'How many days the named details of who attended are kept; 0 means keep them for ever, where the installation allows it.'],
    'attend.rateLimit.max'          => ['Check-ins allowed per window', 'How many anonymous check-ins are accepted within the time window below, to stop flooding.'],
    'attend.rateLimit.windowSeconds' => ['Check-in time window', 'The length, in seconds, of the window in which anonymous check-ins are counted.'],

    'audit.retentionDays' => ['Keep the activity log for', 'How many days records of who did what are kept; 0 means they are never deleted.'],

    'auth.allowGoogleLogin'    => ['Allow Google sign-in (old switch)', 'An older switch for Google sign-in.' . $unused],
    'auth.allowMS365Login'     => ['Allow Microsoft sign-in (old switch)', 'An older switch for Microsoft 365 sign-in.' . $unused],
    'auth.allowWordPressLogin' => ['Allow WordPress sign-in', 'An older switch for signing in with a WordPress account.' . $unused],
    'auth.captcha.priority'    => ['Robot check services, in order', 'Which robot-check services to try, first choice first, separated by commas.'],
    'auth.google.clientID'     => ['Google sign-in: client ID', 'The ID Google gave you for signing in with Google.'],
    'auth.google.clientSecret' => ['Google sign-in: client secret', 'The secret Google gave you for signing in with Google.'],
    'auth.google.directory.adminEmail' => ['Google directory: administrator to act as', 'The Google Workspace administrator the portal\'s service account acts as when it reads groups and the people list (read-only).'],
    'fileLinks.enabled' => ['Linked files: switched on', 'Whether people with permission may link OneDrive, SharePoint and Google Drive files into Documents. Set it on Admin, Integrations, Linked files.'],
    'fileLinks.microsoft.clientID' => ['Linked files: Microsoft app ID', 'The application ID of the Microsoft app registration used to browse OneDrive and SharePoint.'],
    'fileLinks.microsoft.clientSecret' => ['Linked files: Microsoft app secret', 'The secret of the Microsoft app registration. It is stored encrypted and never shown back.'],
    'fileLinks.microsoft.tenant' => ['Linked files: Microsoft directory', 'Which Microsoft directory may sign in to link files. "common" allows any work or school account.'],
    'fileLinks.google.clientID' => ['Linked files: Google client ID', 'The client ID of the Google app used to pick Google Drive files.'],
    'fileLinks.google.clientSecret' => ['Linked files: Google client secret', 'The client secret of the Google app. It is stored encrypted and never shown back.'],
    'fileLinks.google.apiKey' => ['Linked files: Google API key', 'The browser key the Google file picker needs.'],
    'fileLinks.google.appID' => ['Linked files: Google project number', 'The project number of the Google app, needed by the file picker.'],
    'fileLinks.mode' => ['Linked files: how far people may reach', '"named" (the default) lets a person link what they own or what an administrator named; "links" allows pasted web addresses only; "wide" asks Microsoft or Google for a wider read permission and needs the warning acknowledged. Set it on Admin, Integrations, Linking files.'],
    'fileLinks.wideAcknowledged' => ['Linked files: wide reading acknowledged', 'Set to 1 only by the page, after a global administrator ticked the warning. "wide" has no effect without it.'],
    'fileLinks.orgMode' => ['Linked files: this organisation\'s own choice', 'An organisation may choose the same as the installation or narrower, never wider. Empty means follow the installation.'],
    'auth.google.directory.serviceKey' => ['Google directory: service account key', 'The key file of the Google service account the portal reads groups and the people list with. Set it on Admin, Integrations, Google directory.'],
    'auth.google.hostedDomain' => ['Google sign-in: allowed domain', 'If filled in, the Google Workspace domain that people signing in with Google should belong to.'],
    'auth.google.redirectURI'  => ['Google sign-in: return address', 'The web address Google sends people back to after they sign in.'],
    'auth.hcaptcha.secretKey'  => ['hCaptcha secret key', 'The secret key for the hCaptcha robot check.'],
    'auth.hcaptcha.siteKey'    => ['hCaptcha site key', 'The public key for the hCaptcha robot check.'],
    'auth.method'              => ['Main sign-in method', 'An older record of the main way people sign in.' . $unused],
    'auth.ms365.appwide.clientID'     => ['Microsoft 365 (portal): client ID', 'The ID Microsoft gave you for the portal\'s own use of Microsoft 365, such as sending e-mail.'],
    'auth.ms365.appwide.clientSecret' => ['Microsoft 365 (portal): client secret', 'The secret Microsoft gave you for the portal\'s own use of Microsoft 365.'],
    'auth.ms365.appwide.redirectURI'  => ['Microsoft 365 (portal): return address', 'The return web address registered with Microsoft for the portal\'s own connection.'],
    'auth.ms365.defaultFrom'          => ['Microsoft 365: from address', 'The address e-mail sent through Microsoft 365 comes from.'],
    'auth.ms365.defaultReplyTo'       => ['Microsoft 365: reply address', 'The address replies to e-mail sent through Microsoft 365 go to.'],
    'auth.ms365.enduser.clientID'     => ['Microsoft sign-in: client ID', 'The ID Microsoft gave you for members signing in with Microsoft.'],
    'auth.ms365.enduser.clientSecret' => ['Microsoft sign-in: client secret', 'The secret Microsoft gave you for members signing in with Microsoft.'],
    'auth.ms365.enduser.redirectURI'  => ['Microsoft sign-in: return address', 'The web address Microsoft sends people back to after they sign in.'],
    'auth.ms365.tenantID'             => ['Microsoft 365: tenant ID', 'The ID of your organisation\'s own Microsoft 365 account.'],
    'auth.ms365.tenantOnly'           => ['Microsoft sign-in: your organisation only', 'An older switch for limiting Microsoft sign-in to your own Microsoft 365 accounts.' . $unused],
    'auth.password.maxLength'        => ['Longest password', 'The most characters a password may have.'],
    'auth.password.minLength'        => ['Shortest password', 'The fewest characters a password may have.'],
    'auth.password.requireLowercase' => ['Passwords need a small letter', 'Whether a password must contain a lower-case letter.'],
    'auth.password.requireNumber'    => ['Passwords need a number', 'Whether a password must contain a digit.'],
    'auth.password.requireSpecial'   => ['Passwords need a symbol', 'Whether a password must contain a character that is not a letter or number.'],
    'auth.password.requireUppercase' => ['Passwords need a capital letter', 'Whether a password must contain an upper-case letter.'],
    'whatsapp.selfApprove'           => ['WhatsApp public messages: writer may approve their own', 'Whether the person who writes a public WhatsApp message may also approve it. Off means a different person must approve it. Turn it on only if one person looks after all of it.'],
    'auth.password.selfAdd'          => ['Members may add a password', 'Whether somebody who signs in with Microsoft, Google or a passkey may add a password to their own account.'],
    'auth.passwordReset.tokenExpiry' => ['Password reset link lasts', 'How many minutes a "forgot my password" link works for.'],
    'auth.rateLimit.maxAttempts'           => ['Failed sign-ins allowed per connection', 'How many failed sign-ins one internet connection may make within the time window before it is paused.'],
    'auth.rateLimit.maxAttemptsByUsername' => ['Failed sign-ins allowed per account', 'How many failed sign-ins are allowed for one username within the time window before it is paused.'],
    'auth.rateLimit.windowMinutes'         => ['Failed sign-in time window', 'The length, in minutes, of the window in which failed sign-ins are counted.'],
    'auth.recaptcha.secretKey'    => ['reCAPTCHA secret key', 'The secret key for Google\'s reCAPTCHA robot check.'],
    'auth.recaptcha.siteKey'      => ['reCAPTCHA site key', 'The public key for Google\'s reCAPTCHA robot check.'],
    'auth.recaptcha.v3.action'    => ['reCAPTCHA v3 action name', 'A technical label sent to reCAPTCHA version 3; leave it alone unless support asks.'],
    'auth.recaptcha.v3.threshold' => ['reCAPTCHA v3 strictness', 'How sure reCAPTCHA version 3 must be that a visitor is a person, from 0 (lets anybody through) to 1 (strictest).'],
    'auth.recaptcha.version'      => ['reCAPTCHA version', 'Which version of reCAPTCHA your keys are for: v2 or v3.'],
    'auth.sso.groupGate.enabled'  => ['Only people in listed Microsoft groups may sign in with Microsoft', 'Whether a Microsoft sign-in is accepted only from people in the groups listed at Admin, Integrations, Who may sign in. Off by default.'],
    'auth.sso.createAccounts'     => ['Create accounts on first sign-in', 'Whether somebody signing in with Microsoft or Google for the first time, with no account yet, is given one.'],
    'auth.totpEnabled'            => ['Two-step sign-in (old switch)', 'An older switch for sign-in codes from an authenticator app.' . $unused],
    'auth.totpIssuer'             => ['Name shown in authenticator apps', 'The name people see beside their code in an app such as Google Authenticator.'],
    'auth.turnstile.secretKey'    => ['Turnstile secret key', 'The secret key for Cloudflare\'s Turnstile robot check.'],
    'auth.turnstile.siteKey'      => ['Turnstile site key', 'The public key for Cloudflare\'s Turnstile robot check.'],
    'auth.staySignedIn.days' => ['Stay signed in for', 'How many days a member who ticks "stay signed in" is remembered on that browser (0 to 30; 0 is off). Set on Admin, Settings, Member limits.'],
    'auth.twoFactor.trustedDeviceDays' => ['Remember a trusted device for', 'How many days a device a person has chosen to trust can skip the sign-in code.'],
    'auth.twoStep.requireAdmins'  => ['Administrators must use two-step sign-in', 'Whether administrators are required to set up a second step, such as a code from their phone.'],
    'auth.webauthn.rpID'          => ['Passkeys: website domain', 'The domain name passkeys are tied to.'],
    'auth.webauthn.rpName'        => ['Passkeys: name shown', 'The name a person\'s device shows when they create a passkey for this portal.'],

    'backup.offsite.alertEmail'   => ['Off-site backup: who to tell if it fails', 'The e-mail address told when a copy to the off-site location fails; empty means nobody.'],
    'backup.offsite.destination'  => ['Off-site backup: type of destination', 'The kind of place copies of backups are sent to.'],
    'backup.offsite.enabled'      => ['Off-site backup', 'Whether the off-site backup script sends copies away from this server (1 is on, 0 is off).'],
    'backup.offsite.keepMonthly'  => ['Off-site backup: monthly copies kept', 'How many monthly copies to keep at the off-site location.'],
    'backup.offsite.keepWeekly'   => ['Off-site backup: weekly copies kept', 'How many weekly copies to keep at the off-site location.'],
    'backup.offsite.rcloneRemote' => ['Off-site backup: rclone destination', 'The name and folder of the destination as set up in rclone, the copying program.'],
    'backup.schedule.frequency'   => ['How often to back up', 'How often the scheduled backup job makes a new backup.'],
    'backup.schedule.keep'        => ['Backups to keep', 'How many scheduled backups are kept on this server.'],

    'branding.hidePoweredBy' => ['Hide "Powered by"', 'When on, the "Powered by" line for the software maker is left off the pages.'],

    'calendar.defaultView'                 => ['Calendar opens showing', 'Which view the calendar opens in, such as month.'],
    'calendar.publicSubmit.allowAnonymous' => ['Event suggestions without an account', 'Whether visitors who are not signed in may suggest an event.'],
    'calendar.publicSubmit.enabled'        => ['Event suggestions', 'Whether the "suggest an event" form is open.'],
    'calendar.publicSubmit.notifySubmitter' => ['Tell people their suggestion was approved', 'An older switch for that message.' . $unused],
    'calendar.publicSubmit.requireCaptcha' => ['Robot check on event suggestions', 'Whether the "suggest an event" form asks visitors to pass a robot check.'],
    'calendar.repeat.maxOccurrences'       => ['Most dates in a repeating event', 'The most dates one repeating event may create.'],
    'calendar.repeat.maxYears'             => ['Furthest a repeating event may run', 'How many years ahead a repeating event may create dates.'],

    'capabilities.locked' => ['Permissions reserved by the installation', 'Permissions that individual organisations may not hand to other roles; changed on Admin, Roles.'],

    'care.redact_after_days' => ['Hide care notes after', 'A number of days intended for hiding old care notes.' . $unused],

    'cfstream.accountID'                => ['Cloudflare account ID', 'The ID of your Cloudflare account.'],
    'cfstream.allowedOrigins'           => ['Websites that may play the videos', 'The websites allowed to show your videos, as Cloudflare expects them.'],
    'cfstream.apiToken'                 => ['Cloudflare access token', 'The secret token that lets the portal manage videos in your Cloudflare account.'],
    'cfstream.customerCode'             => ['Cloudflare customer code', 'The short code in the web address of your Cloudflare Stream videos.'],
    'cfstream.defaultRequireSignedUrls' => ['New videos are private by default', 'Whether a newly uploaded video starts off playable only through a time-limited link from the portal.'],
    'cfstream.maxUploadDurationSeconds' => ['Longest video', 'The longest video that may be uploaded, in seconds (3600 is one hour).'],
    'cfstream.signingKeyID'             => ['Cloudflare signing key ID', 'The ID of the key used to make time-limited video links.'],
    'cfstream.signingKeyPem'            => ['Cloudflare signing key', 'The secret key used to make time-limited video links.'],
    'cfstream.tokenTtlSeconds'          => ['Private video link lasts', 'How many seconds a time-limited video link works for (21600 is six hours).'],
    'cfstream.uploadMintPerHour'        => ['Video uploads per hour', 'How many video uploads may be started in an hour.'],

    'chat.autoApprove'             => ['Show chat messages without checking', 'When on, chat messages appear at once; when off, a moderator approves them first.'],
    'chat.maxBodyChars'            => ['Longest chat message', 'The most characters one chat message may have.'],
    'chat.maxMsgsPerWindow'        => ['Chat messages allowed per window', 'How many messages one person may send within the time window below.'],
    'chat.profanityList'           => ['Words to block in chat', 'Words that are not allowed in chat messages, separated by commas.'],
    'chat.promptDefaultExpirySecs' => ['Chat prompts disappear after', 'How many seconds a prompt published to the chat stays on screen unless another time is chosen.'],
    'chat.windowSeconds'           => ['Chat message time window', 'The length, in seconds, of the window in which one person\'s messages are counted.'],

    'display.dateFormat'     => ['Date format', 'How a date is written, using PHP\'s date letters (j M Y gives 3 May 2026).'],
    'display.dateTimeFormat' => ['Date and time format', 'How a date with a time is written, using PHP\'s date letters (j M Y H:i gives 3 May 2026 19:30).'],
    'display.timeFormat'     => ['Time format', 'How a time is written, using PHP\'s date letters (H:i gives 19:30).'],

    'documents.api.maxUploadBytes' => ['Largest document through the API', 'The largest document other software may upload, in bytes (10485760 is 10 MB).'],
    'documents.maxFileSize'        => ['Largest document', 'The largest document somebody may upload, in bytes (10485760 is 10 MB).'],

    'errors.retentionDays' => ['Keep the error log for', 'How many days records of technical faults are kept; 0 counts as a year.'],

    'events.registrationRetentionDays'    => ['Keep event registrations for', 'How many days after an event the details people gave when registering are kept; 0 means keep them indefinitely.'],
    'events.registrationRetentionMaxDays' => ['Longest registrations may be kept', 'The most days any organisation on this installation may keep event registrations; 0 means no maximum.'],
    'events.registrationRetentionRun'     => ['Delete old event registrations', 'Whether the scheduled clear-out deletes registrations once their keeping period has passed.'],

    'exchangeRates.fetch' => ['Fetch exchange rates', 'Whether the portal downloads the European Central Bank\'s daily exchange rates; changed on Admin, Exchange rates.'],

    'expenses.approvalThreshold'       => ['Large claim threshold', 'The claim total, in your currency (500.00 is five hundred), used to decide when a claim counts as large and may need a treasurer.'],
    'expenses.emailNotifications'      => ['Expense e-mails', 'Whether the portal sends e-mails about expense claims.'],
    'expenses.followUpDays'            => ['Expense payment: wait before asking', 'The number of working days the "claim paid" e-mail asks people to wait before asking where the money is.'],
    'expenses.reminder.throttleHours'  => ['Gap between expense reminders', 'The fewest hours between two reminders about waiting expense claims.'],
    'expenses.requireTreasuryApproval' => ['Large claims need a treasurer', 'Whether a claim over the large claim threshold must also be approved by somebody with the Treasurer role.'],

    'features.darkModeEnabled'   => ['Dark mode', 'An older switch for dark mode.' . $unused],
    'features.timezoneAwareness' => ['Time zone awareness', 'An older switch for time zone handling.' . $unused],

    'feeds.maxEventsPerFeed' => ['Most events from one calendar', 'The most events the portal will take from a single imported calendar; empty uses the built-in limit.'],

    'forms.allowPublic'           => ['Public forms', 'Whether a form can be opened and filled in by people who are not signed in.'],
    'forms.responseRetentionDays' => ['Keep form answers for', 'A number of days intended for clearing out old form answers.' . $unused],

    'geo.autoGeocode'          => ['Find map positions automatically', 'Whether the portal looks up the map position of an address by itself when the address is saved.'],
    'auth.ssoGroups.installationAllowed' => ['Allow sign-in groups for organisations', 'Whether any organisation on this installation may use roles from Microsoft or Google groups. Change it on Admin, Integrations, Sign-in groups, by a global administrator.'],
    'geo.addressSuggest'       => ['Suggest addresses as people type', 'Whether address boxes offer suggestions while somebody types. This sends the half-typed address to an outside company (Photon, which uses OpenStreetMap data); it is on unless a global administrator switches it off.'],
    'geo.cache.retentionDays'  => ['Remember map look-ups for', 'How many days the answer to an address look-up is remembered before it is deleted.'],
    'geo.google.apiKey'        => ['Google Maps key', 'The secret key for looking up addresses with Google.'],
    'geo.nominatim.lastCallAt' => ['Last OpenStreetMap look-up', 'When the portal last asked OpenStreetMap for an address, so it does not ask too often; the portal looks after this itself.'],

    'giving.charityName'               => ['Registered charity name', 'The charity name printed on giving statements; if empty, the organisation\'s own name is used.'],
    'giving.charityNumber'             => ['Charity number', 'Your registered charity number.'],
    'giving.countRequiresTwoCounters'  => ['Two people must count the offering', 'Whether a cash count needs two different people to record it.'],
    'giving.hmrcRef'                   => ['HMRC charity reference', 'Your reference number with HMRC.' . $unused],
    'giving.online.maxGift'            => ['Largest online gift', 'The largest single gift accepted online, in pence (or the hundredths of your currency), so 1000000 is 10,000.00.'],
    'giving.reconcile.toleranceDays'   => ['Bank matching window', 'How many days apart a bank statement line and a recorded gift may be and still be suggested as a match.'],
    'giving.retention.confirmed'       => ['Donor keeping period confirmed', 'Whether somebody has confirmed how long donor records must be kept; nothing is cleared until they have.'],
    'giving.retention.confirmedOn'     => ['Donor keeping period confirmed on', 'The date on which the keeping period for donor records was confirmed.'],
    'giving.retention.countryCode'     => ['Country for donor record rules', 'The country whose usual rule is suggested for how long donor records are kept.'],
    'giving.retention.hold'            => ['Hold all donor records', 'When on, no donor names or addresses are cleared, whatever their age.'],
    'giving.retention.maxYears'        => ['Longest donor records may be kept', 'The most years an organisation may choose to keep donor records for; 0 means no maximum.'],
    'giving.retention.scope'           => ['Which gifts keep the donor\'s details', 'Whether a donor\'s details are kept for every gift or only for gifts that have a receipt.'],
    'giving.retention.taxReceipts'     => ['We issue tax receipts', 'Whether your organisation issues tax receipts, which changes how receipted gifts are described.'],
    'giving.retention.yearEnd'         => ['Financial year end', 'The day your financial year ends, which the keeping period for donor records is counted from.'],
    'giving.retention.years'           => ['Keep donor records for', 'How many years a donor\'s name and address are kept with their gifts.'],
    'giving.statements.batchPerRun'    => ['Statements sent per run', 'How many giving statements the scheduled job sends each time it runs.'],
    'giving.statements.emailSubject'   => ['Statement e-mail subject', 'The subject line of the e-mail carrying a giving statement; {year} is replaced by the year.'],

    'hymns.remote.apiKey'   => ['Hymn service key', 'The secret key for the online hymn service.'],
    'hymns.remote.baseUrl'  => ['Hymn service address', 'The web address of the online hymn service.'],
    'hymns.remote.cacheTtl' => ['Remember hymn results for', 'How many seconds an answer from the hymn service is remembered (86400 is one day).'],
    'hymns.remote.enabled'  => ['Online hymn search', 'Whether hymns are looked up from the online hymn service.'],
    'hymns.remote.host'     => ['Hymn service host name', 'The host name of the online hymn service, if it needs one.'],

    'i18n.defaultLocale' => ['Default language', 'The language code used when nothing else says which language to show (en is English).'],
    'i18n.enabled'       => ['Languages switch', 'An older switch for showing the portal in other languages.' . $unused],

    'invites.default_expiry_days' => ['Invitations last', 'How many days a new invitation link works for unless another period is chosen.'],
    'invites.default_role'        => ['Usual role for invited people', 'The role suggested for a new invitation.'],

    'mail.defaultFromAddress'            => ['From address', 'The e-mail address the portal\'s messages come from.'],
    'mail.defaultFromName'               => ['From name', 'The name the portal\'s messages appear to come from.'],
    'mail.defaultReplyTo'                => ['Reply address', 'The e-mail address replies to the portal\'s messages go to.'],
    'mail.fallbackProvider'              => ['Backup way of sending', 'A second way of sending e-mail, chosen for when the main one is not available; empty means none.'],
    'mail.google.delegateUser'           => ['Google mail: send as', 'The Google Workspace mailbox the portal sends e-mail as.'],
    'mail.google.serviceAccountKeyFile'  => ['Google mail: key file', 'Where on the server the Google service account key file is kept.'],
    'mail.limit.perHour'                 => ['Recipients per hour', 'The most recipients the portal will send e-mail to in an hour, for hosts that limit sending.'],
    'mail.log.retentionDays'             => ['Keep the e-mail log for', 'How many days the record of e-mails sent is kept.'],
    'mail.ms365.saveToSentItems'         => ['Keep a copy in Sent Items', 'Whether e-mail sent through Microsoft 365 is also saved in the mailbox\'s Sent Items.'],
    'mail.ms365.sharedMailbox'           => ['Microsoft 365 shared mailbox', 'The address of the shared mailbox e-mail is sent from.'],
    'mail.ms365.sharedMailboxName'       => ['Microsoft 365 shared mailbox name', 'The display name of that shared mailbox.'],
    'mail.provider'                      => ['How e-mail is sent', 'Which service sends the portal\'s e-mail: Microsoft 365, Google or an ordinary mail server (SMTP).'],
    'mail.queue.holdDays'                => ['Keep held messages for', 'How many days a message that is waiting for somebody to sort out a problem is kept.'],
    'mail.queue.keepFailedDays'          => ['Keep failed messages for', 'How many days a message that could not be sent is kept before it is deleted.'],
    'mail.queue.maxAgeHours'             => ['Give up on a message after', 'How many hours a waiting message stays worth sending.'],
    'mail.queue.retryHours'              => ['Keep retrying for', 'How many hours the portal keeps trying again to send a message that failed.'],
    'mail.sendFromSharedMailbox'         => ['Send from the shared mailbox (old switch)', 'An older switch for sending from a shared mailbox.' . $unused],
    'mail.smtp.certCheck'                => ['Mail server certificate check', 'Whether the portal checks the mail server\'s security certificate; changed on the e-mail page.'],
    'mail.smtp.certCheckOffAt'           => ['Certificate check switched off at', 'When the certificate check was switched off; the portal looks after this itself.'],
    'mail.smtp.host'                     => ['Mail server name', 'The name of your outgoing mail server (SMTP server).'],
    'mail.smtp.password'                 => ['Mail server password', 'The password for your outgoing mail server.'],
    'mail.smtp.port'                     => ['Mail server port', 'The port number of your outgoing mail server, usually 587 or 465.'],
    'mail.smtp.security'                 => ['Mail server encryption', 'How the connection to your mail server is encrypted, such as STARTTLS.'],
    'mail.smtp.username'                 => ['Mail server username', 'The username for your outgoing mail server.'],
    'mail.useGraphAPI'                   => ['Use Microsoft Graph (old switch)', 'An older switch for sending through Microsoft 365.' . $unused],

    'maintenance.cronToken' => ['Scheduled job key: housekeeping', 'A secret your host\'s scheduler must include when it runs housekeeping jobs such as backups and clear-outs.'],

    'milestones.digest_enabled'    => ['Milestones summary e-mail', 'Whether a summary e-mail of upcoming birthdays and anniversaries is sent.'],
    'milestones.digest_recipients' => ['Milestones summary goes to', 'The short names of the roles whose holders receive the milestones summary e-mail, separated by commas.'],

    'monitoring.environment' => ['Monitoring: environment name', 'The name this copy of the portal reports itself as, such as live or test.'],
    'monitoring.sampleRate'  => ['Monitoring: share of faults reported', 'What share of faults is sent to the monitoring service, from 0 (none) to 1 (all).'],
    'monitoring.sentryDsn'   => ['Monitoring: Sentry address', 'The address Sentry gave you for receiving fault reports.'],

    'multisite.detectionMode' => ['How organisations are told apart', 'How the portal decides which organisation a visit is for; changed at Admin, Organisations.'],
    'multisite.enabled'       => ['More than one organisation', 'Whether this portal serves several organisations; changed at Admin, Organisations.'],

    'newsletter.batchPerHour'      => ['Newsletter e-mails per hour', 'How many newsletter e-mails are meant to go out in an hour.'],
    'newsletter.fromAddress'       => ['Newsletter from address', 'The e-mail address newsletters come from.'],
    'newsletter.fromName'          => ['Newsletter from name', 'The name newsletters appear to come from.'],
    'newsletter.mailermatt.apiKey' => ['MailerMatt key', 'The secret key for sending newsletters through MailerMatt.'],
    'newsletter.mailermatt.baseUrl' => ['MailerMatt address', 'The web address of the MailerMatt service.'],
    'newsletter.provider'          => ['How newsletters are sent', 'Whether newsletters go through the portal\'s own e-mail or an outside service.'],
    'newsletter.trackClicks'       => ['Count newsletter link clicks', 'Whether links in newsletters are counted when readers press them (1 is on, 0 is off).'],
    'newsletter.trackOpens'        => ['Count newsletter opens', 'Whether the portal tries to count how many people open a newsletter (1 is on, 0 is off).'],

    'noticeboard.foyer.permitted' => ['Foyer screen: what organisations may show', 'The widest choice of posters an organisation may put on its foyer screen; "public" means public posters only.'],
    'noticeboard.alertMode' => ['Noticeboard: when new-notice alerts go out', '"A" holds the pop-up between 9 pm and 8 am and sends the weekly e-mail on Monday at 7 am; "B" sends the pop-up at once and the weekly e-mail on Friday afternoon; "C" is like A but each member chooses their e-mail day. Members only get alerts they switched on themselves.'],
    'noticeboard.alertModeLocked' => ['Noticeboard: installation chooses the alert timing', '1 means this installation\'s alert timing is used and an organisation cannot choose its own; 0 lets each organisation choose.'],
    'noticeboard.suggestRule' => ['Noticeboard: who may suggest a notice', '"nobody" (the default), "permission" (only people holding the suggest permission, and administrators) or "members" (every member who can see the board). Managers approve or send back each suggestion. The stricter of this and the installation\'s limit applies.'],
    'noticeboard.suggestRuleLimit' => ['Noticeboard: loosest suggestion rule an organisation may choose', 'The loosest rule an organisation may choose for who may suggest notices; "members" lets organisations choose any of the three.'],
    'noticeboard.autoEventsAllowed' => ['Noticeboard: automatic event notices allowed', 'Whether a board may be set to carry upcoming calendar events by itself. 1 allows it, 0 does not. An organisation may only choose the same or stricter.'],
    'noticeboard.eventCardMode' => ['Noticeboard: events without a poster', '"generated" makes a plain card (name, date, time, place) for an event that has no poster or video; "needs-poster" only sends events that have one.'],
    'noticeboard.sendEventRuleLimit' => ['Noticeboard: loosest rule an organisation may choose for sending events', '"event-editor" (the default) lets organisations choose any of the three rules; "manager-of-both" or "administrator" stops them choosing anything looser. The stricter of this and the organisation\'s own choice applies.'],
    'noticeboard.sendEventRule' => ['Noticeboard: who may send an event to a board', '"manager-of-both" (the default) needs a manager of the event and of the board, "event-editor" lets anybody who can edit the event, "administrator" is administrators only. The stricter of the installation and the organisation applies.'],
    'noticeboard.foyer.shows'     => ['Foyer screen: what it shows', 'Which posters appear on the foyer screen; "public" means public posters only.'],
    'noticeboard.upload.maxBytes' => ['Largest poster', 'The largest poster file that may be uploaded, in bytes (15728640 is 15 MB).'],

    'notifications.allowEmail'       => ['E-mail notifications (old switch)', 'An older switch for notifications by e-mail.' . $unused],
    'notifications.allowSMS'         => ['Text notifications (old switch)', 'An older switch for notifications by text message.' . $unused],
    'notifications.digestDay'        => ['Weekly summary day', 'The day of the week named for the weekly summary.'],
    'notifications.digestEnabled'    => ['Weekly summary', 'Whether members are offered a weekly summary in their notification choices.'],
    'notifications.enableDigestMode' => ['Summary mode (old switch)', 'An older switch for summary notifications.' . $unused],
    'notifications.senderName'       => ['Notification sender name (old setting)', 'An older setting for the name on notifications.' . $unused],

    'offboarding.erasureMode'      => ['When a leaver\'s data is erased', 'Whether a leaver\'s data waits for an administrator to approve its erasure (on_request) or is erased automatically once the undo period has passed (after_undo_window).'],
    'offboarding.undo_window_days' => ['Leaver undo period', 'How many days after somebody is marked as a leaver it is treated as still easily undone.'],

    'org.address.city'        => ['Town or city', 'The town or city in your organisation\'s address.'],
    'org.address.countryCode' => ['Country', 'Your organisation\'s country, as a two-letter code such as GB; changed at Admin, Settings, Organisation.'],
    'org.address.line1'       => ['Address line 1', 'The first line of your organisation\'s address.'],
    'org.address.line2'       => ['Address line 2', 'The second line of your organisation\'s address.'],
    'org.address.postcode'    => ['Postcode', 'Your organisation\'s postcode.'],
    'org.address.region'      => ['County or region', 'The county or region in your organisation\'s address.'],
    'org.currency'            => ['Currency', 'The currency your organisation keeps its money in, as a three-letter code such as GBP; changed at Admin, Settings, Organisation.'],
    'org.latitude'            => ['Map position: latitude', 'How far north or south your organisation is, used for maps.'],
    'org.longitude'           => ['Map position: longitude', 'How far east or west your organisation is, used for maps.'],
    'org.what3words'          => ['what3words address', 'Your organisation\'s three-word location from what3words.'],

    'payments.gocardless.token'         => ['GoCardless access token', 'The secret token for taking payments through GoCardless.'],
    'payments.gocardless.webhookSecret' => ['GoCardless notification secret', 'The secret used to check that payment messages really come from GoCardless.'],
    'payments.paypal.clientId'          => ['PayPal client ID', 'The ID PayPal gave you for taking payments.'],
    'payments.paypal.mode'              => ['PayPal: test or live', 'Whether PayPal payments are practice ones (sandbox) or real ones (live).'],
    'payments.paypal.secret'            => ['PayPal secret', 'The secret PayPal gave you for taking payments.'],
    'payments.paypal.webhookId'         => ['PayPal notification ID', 'The ID PayPal gave you for the messages it sends back about payments.'],
    'payments.provider'                 => ['Payment company', 'Which company takes online payments.'],
    'payments.stripe.publishable'       => ['Stripe publishable key', 'The public key Stripe gave you.'],
    'payments.stripe.secret'            => ['Stripe secret key', 'The secret key Stripe gave you.'],
    'payments.stripe.webhookSecret'     => ['Stripe notification secret', 'The secret used to check that payment messages really come from Stripe.'],
    'payments.test_mode'                => ['Payments in test mode', 'Whether online payments are practice ones that move no real money (1 is test, 0 is live).'],

    'photos.defaultVisibility' => ['Who sees a new album', 'Who can see a photo album when no choice has been made for it.'],
    'photos.maxUploadMb'       => ['Largest photo', 'The largest photo somebody may upload, in megabytes.'],

    'portal.alerts.cooldown_minutes' => ['Gap between fault alerts', 'The fewest minutes between two alert e-mails about faults.'],
    'portal.alerts.recipients'       => ['Fault alerts go to', 'The e-mail addresses told when the portal has a serious fault.'],
    'portal.alerts.severities'       => ['Which faults send an alert', 'How serious a fault must be to send an alert, separated by commas.'],
    'portal.alphaAccessRoles'        => ['Who may use the early test copy', 'The roles allowed into the earliest (alpha) test copy of the portal.'],
    'portal.backups.alert_recipients' => ['Missed backup alerts go to', 'The e-mail addresses told when there has been no recent backup, separated by commas.'],
    'portal.backups.max_age_hours'   => ['Backup counts as missed after', 'How many hours without a new backup before the portal raises an alert.'],
    'portal.betaAccessRoles'         => ['Who may use the test copy', 'The roles allowed into the beta test copy of the portal.'],
    'portal.demo_mode.enabled'       => ['Demonstration data tools', 'Whether the tool for loading made-up demonstration data may be used; leave off on a real portal.'],
    'portal.devAccessRoles'          => ['Who may use the development copy', 'The roles allowed into the development copy of the portal.'],
    'portal.first_run.dismissed'     => ['Getting started list hidden', 'Whether the "getting started" checklist has been dismissed.'],
    'portal.first_run.steps.choose_apps'        => ['Getting started: choose apps', 'Whether the "choose the apps you use" step of the getting started list is ticked off.'],
    'portal.first_run.steps.email_delivery'     => ['Getting started: e-mail set up', 'Whether the "set up e-mail" step of the getting started list is ticked off.'],
    'portal.first_run.steps.first_announcement' => ['Getting started: first announcement', 'Whether the "post an announcement" step of the getting started list is ticked off.'],
    'portal.first_run.steps.invite_users'       => ['Getting started: invite people', 'Whether the "invite people" step of the getting started list is ticked off.'],
    'portal.first_run.steps.retention_cron'     => ['Getting started: scheduled clear-out', 'Whether the "schedule the clear-out job" step of the getting started list is ticked off.'],
    'portal.first_run.steps.site_branding'      => ['Getting started: branding', 'Whether the "add your name and logo" step of the getting started list is ticked off.'],
    'portal.first_run.steps.test_backup'        => ['Getting started: test a backup', 'Whether the "test a backup" step of the getting started list is ticked off.'],
    'portal.gatekeeper.enabled'      => ['Restrict test copies', 'Whether test copies of the portal let in only the roles chosen for them.'],
    'portal.headers.coop'            => ['Security header: opener policy', 'A technical browser security rule; leave it alone unless support asks.'],
    'portal.headers.corp'            => ['Security header: resource policy', 'A technical browser security rule; leave it alone unless support asks.'],
    'portal.headers.permissions_policy' => ['Security header: device permissions', 'Which device features, such as the camera, pages may ask for; leave it alone unless support asks.'],
    'portal.headers.referrer_policy' => ['Security header: referrer policy', 'How much of the page address other websites are told when somebody follows a link; leave it alone unless support asks.'],
    'portal.headers.strict_transport_security' => ['Security header: always use HTTPS', 'Tells browsers to use a secure connection to this portal; leave it alone unless support asks.'],
    'portal.headers.x_frame_options' => ['Security header: framing', 'Whether other websites may show the portal\'s pages inside their own; leave it alone unless support asks.'],
    'portal.i18n.minimum_coverage_for_switcher' => ['How translated a language must be', 'How complete a translation must be, from 0 to 1, before that language appears in the language menu; 0 shows them all.'],
    'portal.industry'                => ['Type of organisation', 'What kind of organisation this is, which sets some default wording and branding.'],
    'portal.installed_version'       => ['Database version', 'The portal version the database was last upgraded to; the portal looks after this itself.'],
    'portal.maintenance.active'      => ['Maintenance mode', 'When on (1), the portal shows a "back shortly" page to everybody except administrators.'],
    'portal.maintenance.message'     => ['Maintenance message', 'The message shown on the "back shortly" page.'],
    'portal.emergency.active'        => ['Emergency shutdown', 'When on (1), the portal is offline for everybody except global administrators. Switched only from Admin, Maintenance, Emergency shutdown.'],
    'portal.qr.cuercode.api_endpoint' => ['CuerCode address', 'The web address of the CuerCode QR code service.'],
    'portal.qr.cuercode.api_key'     => ['CuerCode key', 'The secret key for the CuerCode QR code service.'],
    'portal.qr.provider'             => ['How QR codes are made', 'Whether QR codes are drawn by the portal itself (local) or by CuerCode.'],
    'portal.rollout.pilot_mode'      => ['Pilot mode', 'An older switch marking the portal as a pilot.' . $unused],
    'portal.sabbath.bypass_critical' => ['Quiet hours: let urgent messages through', 'Whether critical messages are still sent during Sabbath quiet hours (1 is yes).'],
    'portal.sabbath.enabled'         => ['Sabbath quiet hours', 'Whether non-urgent messages are held back during the Sabbath (1 is on, 0 is off).'],
    'portal.sabbath.end_offset_minutes' => ['Quiet hours: adjust the end by', 'How many minutes to move the end of quiet hours; 0 means no adjustment.'],
    'portal.sabbath.location_lat'    => ['Quiet hours: latitude', 'How far north or south the place is that sunset is worked out for.'],
    'portal.sabbath.location_lng'    => ['Quiet hours: longitude', 'How far east or west the place is that sunset is worked out for.'],
    'portal.sabbath.method'          => ['Quiet hours: how times are set', 'Whether quiet hours start and end at fixed times or follow sunset.'],
    'portal.sabbath.start_offset_minutes' => ['Quiet hours: adjust the start by', 'How many minutes to move the start of quiet hours; 0 means no adjustment.'],
    'portal.sabbath.timezone'        => ['Quiet hours: time zone', 'The time zone quiet hours are worked out in; empty uses the organisation\'s own.'],
    'portal.schema_newest'           => ['Newest database upgrade recorded', 'The newest database upgrade this portal has recorded; the portal looks after this itself.'],
    'portal.signin.notice'           => ['Message on the sign-in page', 'A short message shown to everybody on the sign-in page.'],
    'portal.support.email'           => ['Support e-mail address', 'Where people are told to write if they need help with the portal.'],
    'portal.tours.welcome_active'    => ['Welcome tour', 'Whether people are offered the guided welcome tour (1 is on, 0 is off).'],
    'portal.trustedProxies'          => ['Trusted proxy addresses', 'Network addresses of servers in front of the portal that may say who a visitor is; leave it alone unless your host tells you.'],
    'portal.trustedProxyHeader'      => ['Trusted proxy header', 'Which header a trusted proxy uses to pass on a visitor\'s network address; leave it alone unless your host tells you.'],
    'portal.upgrade.automatic'       => ['Finish updates by itself', 'Whether the portal finishes an update by itself once the new files are uploaded (1 is on). Changed on the Upgrade page.'],
    'portal.upgrade.backup.enabled'  => ['Back up before an upgrade', 'Whether the portal takes a backup before it upgrades its database (1 is on).'],
    'portal.upgrade.backup.keep_last_n' => ['Upgrade backups to keep', 'How many of the backups taken before upgrades are kept.'],
    'portal.upgrade.fresh_required_below' => ['Oldest version that can upgrade', 'Versions older than this need a fresh installation; empty means any version may upgrade.'],
    'portal.upgrade.require_hostname_confirm' => ['Confirm the web address before an upgrade', 'Whether whoever runs an upgrade must type the portal\'s web address to confirm (1 is on).'],

    'prayer-requests.allowAnonymous'        => ['Anonymous prayer requests', 'Whether a prayer request may be sent without a name.'],
    'prayer-requests.allowCongregationFeed' => ['Congregation prayer list', 'Whether requests can be shared with the whole congregation.'],
    'prayer-requests.allowTestimony'        => ['Answered prayer testimonies', 'Whether an answered prayer request can be turned into a testimony.'],
    'prayer-requests.autoAssign'            => ['Assign prayer requests automatically', 'Whether a new prayer request is given to somebody on the prayer chain by itself.'],
    'prayer-requests.notifyOnAssign'        => ['Tell people when assigned a request', 'Whether somebody is told when a prayer request is assigned to them.'],
    'prayer-requests.requireModeration'     => ['Check prayer requests first', 'Whether a new prayer request waits for a moderator before it appears.'],

    'privacy.allowAccountDelete'      => ['Members may ask to delete their account', 'Whether members are offered a "delete my account" option.'],
    'privacy.contactPerson' => ['Contact person for privacy questions', 'Who the Privacy page names as the person to ask about personal data. Change it on "Who is responsible for personal data", not here.'],
    'privacy.contactEmail'            => ['Privacy contact e-mail', 'The e-mail address shown for questions about personal data.'],
    'privacy.controllerName'          => ['Data controller', 'The name of the organisation responsible for members\' personal data, shown in the privacy notice.'],
    'privacy.cookieBannerEnabled'     => ['Cookie banner', 'Whether visitors are shown the banner about cookies.'],
    'privacy.dataRetentionDays'       => ['Keep consent records for', 'How many days records of people\'s privacy-notice and cookie choices are kept; 0 means keep them for ever.'],
    'privacy.erasureContact'          => ['Erasure requests contact', 'Who your privacy notice tells people to contact to have their data erased.'],
    'privacy.financialRetentionYears' => ['Financial records period in the privacy notice', 'The number of years your privacy notice says financial records are kept; it does not delete anything.'],
    'privacy.networkAddressDays'      => ['Keep network addresses for', 'How many days the internet (IP) addresses stored with records are kept before they are removed; 0 means keep them for ever.'],
    'privacy.outside.gravatar'        => ['Profile pictures from Gravatar', 'Whether members\' pictures may be fetched from Gravatar, which tells that company something about the member.'],
    'privacy.outside.memberMap'       => ['Maps of members\' homes', 'Whether a map of a member\'s home may be shown, which tells OpenStreetMap the location.'],
    'privacy.outside.providerPhoto'   => ['Profile pictures from Google', 'Whether a member\'s picture may be shown from the company they sign in with.'],
    'privacy.policyURL'               => ['Your own privacy policy address', 'The web address of your own privacy policy, if you have one.'],

    'product.name'         => ['Product name', 'What this software calls itself on screen.'],
    'product.publisher'    => ['Software publisher', 'The company shown as the publisher of this software.'],
    'product.publisherUrl' => ['Software publisher\'s website', 'The web address of the publisher, if one is to be linked.'],
    'product.tagline'      => ['Product tagline', 'The short line that goes with the product name.'],

    'public_landing.show_countdown' => ['Countdown on public event pages', 'Whether an event\'s public page shows a countdown to the start (1 is on).'],
    'public_landing.show_qr'        => ['QR code on public event pages', 'Whether an event\'s public page shows a QR code (1 is on).'],

    'public.door.testCopies.permitted' => ['Public feeds from test copies', 'Who a test copy of the portal will answer when your website asks it for events or posters.'],
    'public.events.copiedRule'         => ['Imported events on the website', 'How events copied in from other calendars are allowed onto your public website.'],
    'public.events.noEndListedFor'     => ['How long an event with no end time stays listed', 'How long an event that has no end time stays on your public website; "day" means until the end of its day.'],
    'public.frame.permitted'           => ['Showing portal pages inside your website', 'Whether this installation allows organisations to show the public events page inside their own website.'],

    'push.contact'               => ['Push contact address', 'A contact e-mail or web address given to the companies that deliver push notifications.'],
    'push.endpointHostAllowlist' => ['Allowed push services', 'The push delivery services the portal is willing to send to; leave it alone unless support asks.'],
    'push.golive.auto'           => ['Announce a livestream automatically', 'Whether a "we\'re live" notification is sent by itself when a livestream is due to start.'],
    'push.reminders.broadcast'   => ['Livestream reminders to everyone', 'Whether the livestream reminder notification is sent to everyone signed up for notifications.'],
    'push.ttl.golive'            => ['"We\'re live" notification lasts', 'How many seconds a "we\'re live" notification keeps trying to reach a device that is off (900 is 15 minutes).'],
    'push.ttl.reminder'          => ['Reminder notification lasts', 'How many seconds a reminder notification keeps trying to reach a device that is off (3600 is one hour).'],
    'push.vapidPrivateKey'       => ['Push private key', 'The secret half of the key pair used to send push notifications.'],
    'push.vapidPublicKey'        => ['Push public key', 'The public half of the key pair used to send push notifications.'],

    'reading_plans.daily_reminder' => ['Daily reading reminder', 'An older switch for a daily reading reminder.' . $unused],

    'recordings.max_upload_mb'  => ['Largest recording', 'The largest audio file somebody may upload, in megabytes.'],
    'recordings.podcast_author' => ['Podcast author', 'The author named in the podcast feed of your recordings.'],

    'reminders.enabled' => ['Event reminders: switched on', 'Whether reminders are sent before events.'],

    'reports.builder.maxRows'  => ['Most rows in a report', 'The most rows the report builder will return.'],
    'reports.builder.pageSize' => ['Report rows per page', 'How many rows of a report are shown on one page.'],

    'resources.default_buffer' => ['Gap between bookings', 'The number of minutes suggested between one booking and the next when a new room or resource is set up.'],
    'resources.dayList.mode' => ['Booking form: widest day list', 'What the room-booking form may show about a day\'s bookings: "times" (the default), "title" (times and what each is for) or "who" (times and who booked). It is only a ceiling: the widest any organisation may choose. An organisation that has chosen nothing still shows times only. Set it on Resources, Manage.'],
    'resources.dayList.orgMode' => ['Booking form: this organisation\'s own day list', 'An organisation may choose the same as the installation\'s widest setting or narrower, never wider. Empty means taken times only: the installation\'s setting is a ceiling, not a default.'],
    'resources.lookahead_days' => ['Show bookings this far ahead', 'How many days of future bookings are shown for a room or resource.'],

    'rota.allow_open_swap'          => ['Open swap requests', 'Whether somebody may offer a duty to anybody, and not only to one named person (1 is yes).'],
    'rota.reminder_days_before'     => ['Rota reminder notice', 'How many days before a duty the person is reminded.'],
    'rota.reminders_enabled'        => ['Rota reminders', 'Whether people are reminded about their rota duties (1 is on, 0 is off).'],
    'rota.swap.maxOpenPerDuty'      => ['Open swap requests per duty', 'How many unanswered swap requests there may be for one duty at a time.'],
    'rota.swap.maxRequestsPerDay'   => ['Swap requests per person per day', 'How many swap requests one person may send in a day.'],

    'safeguarding.dbs_renewal_warning_days'      => ['DBS renewal warning', 'How many days before a DBS check runs out it is flagged for renewal.'],
    'safeguarding.dbs_required_for_coordinators' => ['Event coordinators need a DBS check', 'Whether somebody must have a current DBS check to act as an event coordinator (1 is yes).'],

    'service_plans.public_share.enabled' => ['Share service plans by link', 'Whether an order of service can be shared with people who are not signed in.'],

    'site.allowAiIndexing'    => ['Allow AI companies to read public pages', 'Whether AI training crawlers are told they may read the portal\'s public pages.'],
    'site.allowIndexing'      => ['Allow search engines', 'Whether search engines such as Google are told they may list the portal\'s public pages.'],
    'site.brandLogoURL'       => ['Logo address', 'The address of your logo image, used for the podcast feed among other things.'],
    'site.copyrightOrg'       => ['Copyright holder', 'The name after the copyright sign is now set for each organisation, under Admin, Organisations.' . $unused],
    'site.copyrightStartYear' => ['Copyright start year', 'The first year shown in the copyright line.'],
    'site.defaultFromEmail'   => ['Podcast owner e-mail', 'An e-mail address given as the owner in the podcast feed; the address the portal sends from is set under Sending e-mail.'],
    'site.footerText'         => ['Footer text', 'Text intended for the bottom of each page.' . $unused],
    'site.name'               => ['Portal name', 'The name of your portal.'],
    'site.replyToEmail'       => ['Podcast contact e-mail', 'An e-mail address given in the podcast feed when no owner address is set; the reply address for e-mail is set under Sending e-mail.'],
    'site.tagline'            => ['Tagline', 'A short line describing the portal, used for example as the podcast description.'],
    'site.timezoneKeptAt'     => ['Where time zones are kept', 'A marker showing that each organisation keeps its own time zone; the portal looks after this itself.'],
    'site.url'                => ['Portal web address', 'The full web address of this portal, used in links in e-mails.'],

    'small-groups.directory_visible' => ['Members can browse small groups', 'Whether members can see a list of the small groups they could join (1 is yes).'],
    'small-groups.open_enrolment'    => ['Members can join small groups themselves', 'Whether members may join a small group without being added by a leader (1 is yes).'],
    'small-groups.push_attendance'   => ['Add group attendance to Attendance', 'Whether the headcount from a small group meeting is also recorded in the Attendance app (1 is yes).'],

    'sms.aws.accessKey'      => ['Amazon SMS access key', 'The access key for sending texts through Amazon Web Services.'],
    'sms.aws.region'         => ['Amazon SMS region', 'The Amazon Web Services region texts are sent from, such as eu-west-1.'],
    'sms.aws.secret'         => ['Amazon SMS secret key', 'The secret key for sending texts through Amazon Web Services.'],
    'sms.dailyCap'           => ['Texts allowed per day', 'The most text messages that will be sent in a day.'],
    'sms.fromNumber'         => ['Texts come from', 'The phone number or sender name texts are sent from.'],
    'sms.messagebird.apiKey' => ['MessageBird key', 'The secret key for sending texts through MessageBird.'],
    'sms.provider'           => ['Text message company', 'Which company sends the portal\'s text messages.'],
    'sms.twilio.sid'         => ['Twilio account ID', 'Your Twilio account SID, for sending texts through Twilio.'],
    'sms.twilio.token'       => ['Twilio token', 'The secret token for sending texts through Twilio.'],

    'tasks.reminder_lookback_days' => ['Task reminders: catch up over', 'How many days back the reminder job looks for task reminders that are due and have not gone.'],
    'tasks.reminders_enabled'      => ['Task reminders', 'Whether people are reminded about their tasks (1 is on, 0 is off).'],

    'transcription.assemblyai.apiKey' => ['AssemblyAI key', 'The secret key for transcribing with AssemblyAI.'],
    'transcription.batchSize'         => ['Recordings per run', 'How many waiting recordings are transcribed in one run.'],
    'transcription.language'          => ['Language of recordings', 'The language code recordings are assumed to be in (en is English).'],
    'transcription.local.binPath'     => ['Transcription program on the server', 'Where on the server the local transcription program is installed; for your host or developer.'],
    'transcription.local.modelPath'   => ['Transcription model on the server', 'Where on the server the local transcription model file is kept; for your host or developer.'],
    'transcription.monthCapPence'     => ['Monthly spending limit', 'The most transcription may cost in a month, in pence (or the hundredths of your currency), so 5000 is 50.00.'],
    'transcription.openai.apiKey'     => ['OpenAI key', 'The secret key for transcribing with OpenAI.'],
    'transcription.openai.model'      => ['OpenAI model', 'Which OpenAI model is used for transcribing.'],
    'transcription.provider'          => ['Transcription service', 'Which company or program turns recordings into text.'],
    'transcription.retentionDays'     => ['Keep transcripts for', 'How many days the written text of a recording is kept; 0 means keep it for ever, where the installation allows it.'],

    'translation.anthropic.apiKey' => ['Anthropic key', 'The secret key for translating with Anthropic (Claude).'],
    'translation.anthropic.model'  => ['Anthropic model', 'Which Anthropic model is used for translating.'],
    'translation.deepl.apiKey'     => ['DeepL key', 'The secret key for translating with DeepL.'],
    'translation.google.apiKey'    => ['Google Translate key', 'The secret key for translating with Google.'],
    'translation.libre.apiKey'     => ['LibreTranslate key', 'The secret key for translating with LibreTranslate, if your server needs one.'],
    'translation.libre.baseUrl'    => ['LibreTranslate address', 'The web address of the LibreTranslate server.'],
    'translation.monthCallCap'     => ['Translations allowed per month', 'The most translation requests each organisation may send in a month; 0 means no limit.'],
    'translation.monthCapPence'    => ['Monthly spending limit', 'The most translation may cost in a month, in pence (or the hundredths of your currency), so 5000 is 50.00; 0 means no limit.'],
    'translation.openai.apiKey'    => ['OpenAI key', 'The secret key for translating with OpenAI.'],
    'translation.openai.model'     => ['OpenAI model', 'Which OpenAI model is used for translating.'],
    'translation.provider'         => ['Translation service', 'Which company or server does the translating.'],

    'ukgov.bankHolidays.enabled' => ['Bank holidays: on for this organisation', 'Whether this organisation has switched Bank holidays on (1 is on, 0 is off); changed at Admin, Integrations, UK government services.'],
    'ukgov.bankHolidays.withheld' => ['Bank holidays: withheld', 'Whether whoever runs this installation has withheld Bank holidays from every organisation (1 is withheld, 0 is not); changed at Admin, Integrations, UK government services.'],
    'ukgov.govUkSearch.enabled' => ['GOV.UK search: on for this organisation', 'Whether this organisation has switched GOV.UK search on (1 is on, 0 is off); changed at Admin, Integrations, UK government services.'],
    'ukgov.govUkSearch.withheld' => ['GOV.UK search: withheld', 'Whether whoever runs this installation has withheld GOV.UK search from every organisation (1 is withheld, 0 is not); changed at Admin, Integrations, UK government services.'],
    'ukgov.govUkContent.enabled' => ['GOV.UK pages: on for this organisation', 'Whether this organisation has switched GOV.UK pages on (1 is on, 0 is off); changed at Admin, Integrations, UK government services.'],
    'ukgov.govUkContent.withheld' => ['GOV.UK pages: withheld', 'Whether whoever runs this installation has withheld GOV.UK pages from every organisation (1 is withheld, 0 is not); changed at Admin, Integrations, UK government services.'],
    'ukgov.osNames.enabled' => ['Ordnance Survey Names: on for this organisation', 'Whether this organisation has switched Ordnance Survey Names on (1 is on, 0 is off); changed at Admin, Integrations, UK government services.'],
    'ukgov.osNames.withheld' => ['Ordnance Survey Names: withheld', 'Whether whoever runs this installation has withheld Ordnance Survey Names from every organisation (1 is withheld, 0 is not); changed at Admin, Integrations, UK government services.'],
    'ukgov.osPlaces.enabled' => ['Ordnance Survey Places: on for this organisation', 'Whether this organisation has switched Ordnance Survey Places on (1 is on, 0 is off); changed at Admin, Integrations, UK government services.'],
    'ukgov.osPlaces.withheld' => ['Ordnance Survey Places: withheld', 'Whether whoever runs this installation has withheld Ordnance Survey Places from every organisation (1 is withheld, 0 is not); changed at Admin, Integrations, UK government services.'],
    'ukgov.osPlaces.shareWithOrganisations' => ['Ordnance Survey Places: share the installation\'s key', 'Whether organisations without their own key may use the installation\'s key for the paid Ordnance Survey Places service (1 is yes, 0 is no).'],
    'user_reminders.enabled' => ['Member reminders: switched on', 'Whether the daily job that sends members their reminders does anything (1 is on, 0 is off).'],

    'venues.calendar_default_venue' => ['Usual venue for new events', 'The number of the venue filled in for you when you create an event; 0 means none.'],
    'venues.invoice_due_lead_days'  => ['Invoice reminder notice', 'How many days before a venue invoice is due to send a reminder.'],
    'venues.maxFileSize'            => ['Largest venue file', 'The largest file that may be attached to a venue, agreement or invoice, in bytes (10485760 is 10 MB).'],
    'venues.reminder_roles'         => ['Venue reminders go to', 'The roles that receive reminders about venues, separated by commas.'],
    'venues.reminders_enabled'      => ['Venue reminders', 'Whether reminders about venue agreements and invoices are sent (1 is on, 0 is off).'],
    'venues.renewal_lead_days'      => ['Agreement renewal notice', 'How many days before a venue agreement is due for renewal to send a reminder.'],
    'venues.unagreed_lead_days'     => ['Unagreed booking warning', 'How many days before a date at a venue to warn that it has not been agreed yet.'],

    'visitors.followup_initial_days'            => ['First visitor follow-up after', 'How many days after a first visit the follow-up is due.'],
    'visitors.public_capture_enabled'           => ['Public visitor form', 'Whether visitors can fill in their own details on a public form (1 is on, 0 is off).'],
    'visitors.public_capture_needs_robot_check' => ['Robot check on the visitor form', 'Whether the public visitor form asks people to pass a robot check (1 is on, 0 is off).'],

    'w3w.apiKey' => ['what3words key', 'The secret key for looking up what3words addresses.'],

    'webhooks.maxRetries'            => ['Webhook retries', 'A number of retries for messages to other systems.' . $unused],
    'webhooks.payload.retentionDays' => ['Keep webhook messages for', 'How many days the contents of messages to and from other systems are kept; 0 means keep them for ever, where allowed.'],
    'webhooks.anyPort'               => ['Webhooks may use any port', 'Whether a webhook address may use a port number other than the standard ones; changed on the webhooks page.'],
    'webhooks.timeout'               => ['Webhook time-out', 'How many seconds to wait for another system to answer.'],

    'workflows.admin_override'        => ['Administrators can override a workflow', 'Whether an administrator may approve or refuse something at any step of a workflow (1 is yes).'],
    'workflows.announcements.enabled' => ['Announcements need approval', 'Whether new announcements go through an approval workflow before they are published.'],
    'workflows.notify_email'          => ['Workflow e-mails', 'Whether people are e-mailed when something is waiting for their approval (1 is on, 0 is off).'],

    'worship.ccli_account_number'  => ['CCLI licence number', 'Your CCLI copyright licence number for showing song words.'],
    'worship.song_verse_separator' => ['How verses are split', 'A technical pattern for finding where one verse ends and the next begins; a blank line by default.'],

    'preachingplan.enabled' => ['Preaching plan: switched on', 'An older switch from when the preaching plan was a separate app.' . $unused],

    'zoom.clientID'      => ['Zoom client ID', 'The ID Zoom gave you for connecting the portal.'],
    'zoom.clientSecret'  => ['Zoom client secret', 'The secret Zoom gave you for connecting the portal.'],
    'zoom.mode'          => ['Whose Zoom account is used', 'Whether meetings are created with one Zoom account for the organisation or with each person\'s own.'],
    'zoom.webhookSecret' => ['Zoom notification secret', 'The secret used to check that messages really come from Zoom.'],
];

return ['groups' => $groups, 'settings' => $s];
