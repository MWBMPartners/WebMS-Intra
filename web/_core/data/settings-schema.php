<?php
/**
 * web/_core/data/settings-schema.php
 *
 * What KIND of value each setting holds, and which settings appear on the
 * plain-English topic pages of the Settings area (#1240).
 *
 * Read only through Portal\Core\SettingSchema. The words for a setting's
 * name and description stay in settings-labels.php; the question shown on a
 * topic page is here, beside the field, because it belongs to the page.
 *
 * Every type below was taken from the code that READS the setting, not from
 * its name. Two booleans spelt differently are not interchangeable: a reader
 * that asks `=== 'true'` treats a stored '1' as OFF, and one that asks
 * `=== '1'` treats 'true' as OFF. So each on/off setting says which spelling
 * it is written in ('tf' or '10').
 *
 * `tools/audit-checks/check_settings_typed.py` fails when a seeded setting
 * has no type here (or matches no family), and when a key named here is not
 * seeded. `tools/settings-schema-selftest.php` fails when a seeded value
 * does not pass its own check.
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

$tf  = ['t' => 'bool', 'spell' => ['true', 'false']];
$oz  = ['t' => 'bool', 'spell' => ['1', '0']];
$int = static fn (int $min, int $max, string $unit = '', bool $empty = false): array
    => ['t' => 'int', 'min' => $min, 'max' => $max, 'unit' => $unit, 'empty' => $empty];
$enum = static fn (array $values, bool $empty = false): array => ['t' => 'enum', 'values' => $values, 'empty' => $empty];
$txt   = static fn (int $max = 500): array => ['t' => 'text', 'max' => $max];
$area  = static fn (int $max = 5000): array => ['t' => 'textarea', 'max' => $max];
$of    = static fn (string $t): array => ['t' => $t];
$https = ['t' => 'url_https'];
$sec   = ['t' => 'secret'];

$keys = [
    // ── AI helper ──
    'ai_assist.anthropic.model'     => $txt(120),
    'ai_assist.audience'            => $txt(60),
    'ai_assist.anthropic.apiKey'    => $sec,
    'ai_assist.openai.apiKey'       => $sec,
    'ai_assist.enabled'             => $oz,
    'ai_assist.local.baseUrl'       => $of('url_local_ok'),
    'ai_assist.local.model'         => $txt(120),
    'ai_assist.monthCapPence'       => $int(0, 100000000, 'pence'),
    'ai_assist.openai.model'        => $txt(120),
    'ai_assist.provider'            => $enum(['anthropic' => 'Anthropic (Claude)', 'openai' => 'OpenAI', 'local' => 'A model on our own computer']),
    'ai_assist.userDailyCap'        => $int(1, 200, 'per person per day'),

    // ── API ──
    'api.docs.local_assets_only'          => $tf,
    'api.keys.rotationGraceHours'         => $int(0, 720, 'hours'),
    'api.rateLimit.perKey.maxRequests'    => $int(1, 100000, 'requests'),
    'api.rateLimit.perKey.windowMinutes'  => $int(1, 1440, 'minutes'),

    // ── Assets ──
    'assets.digital_link_enabled'             => $tf,
    'assets.enabled'                          => $tf,
    'assets.found_report_retention_days'      => $int(1, 3650, 'days'),
    'assets.gepir_endpoint'                   => $https,
    'assets.gepir_verify_enabled'             => $tf,
    'assets.kiosk_auto_checkout'              => $tf,
    'assets.kiosk_enabled'                    => $tf,
    'assets.kiosk_idle_timeout_seconds'       => $int(10, 3600, 'seconds'),
    'assets.license_seat_block'               => $oz,
    'assets.maxFileSize'                      => $int(1, 1073741824, 'bytes'),
    'assets.public_page_enabled'              => $tf,
    'assets.reminder_lead_days_insurance'     => $int(0, 3650, 'days'),
    'assets.reminder_lead_days_maintenance'   => $int(0, 3650, 'days'),
    'assets.reminder_lead_days_warranty'      => $int(0, 3650, 'days'),
    'assets.reminders_enabled'                => $oz,
    'assets.scan_log_retention_days'          => $int(1, 3650, 'days'),

    // ── Attendance ──
    'attend.anonCounts.visibleTo' => $enum(['admins' => 'Administrators only', 'admins_coordinators' => 'Administrators and coordinators', 'page' => 'Everybody who can open the page']),
    'attend.detailRetentionDays'  => $int(0, 3650, 'days'),
    'attend.rateLimit.max'        => $int(1, 1000000, 'check-ins'),
    'attend.rateLimit.windowSeconds' => $int(1, 86400, 'seconds'),
    'attendance.enabled'          => $tf,
    'audit.retentionDays'         => $int(0, 36500, 'days'),

    // ── Signing in ──
    'auth.allowGoogleLogin'         => $tf,
    'auth.allowMS365Login'          => $tf,
    'auth.allowWordPressLogin'      => $tf,
    'auth.captcha.priority'         => $txt(200),
    'auth.google.clientID'          => $sec,
    'auth.google.clientSecret'      => $sec,
    'auth.google.directory.adminEmail' => $of('email'),
    'auth.google.directory.serviceKey' => $sec,
    'auth.google.hostedDomain'      => $of('hostname_list'),
    'auth.google.redirectURI'       => $sec,
    'auth.hcaptcha.secretKey'       => $sec,
    'auth.hcaptcha.siteKey'         => $sec,
    'auth.method'                   => $txt(50),
    'auth.ms365.appwide.clientID'     => $sec,
    'auth.ms365.appwide.clientSecret' => $sec,
    'auth.ms365.appwide.redirectURI'  => $sec,
    'auth.ms365.defaultFrom'        => $sec,
    'auth.ms365.defaultReplyTo'     => $of('email'),
    'auth.ms365.enduser.clientID'     => $sec,
    'auth.ms365.enduser.clientSecret' => $sec,
    'auth.ms365.enduser.redirectURI'  => $sec,
    'auth.ms365.tenantID'           => $sec,
    'auth.ms365.tenantOnly'         => $tf,
    'auth.password.maxLength'       => ['t' => 'int', 'min' => 8, 'max' => 128, 'unit' => 'characters', 'rule' => 'password_max'],
    'auth.password.minLength'       => ['t' => 'int', 'min' => 8, 'max' => 72, 'unit' => 'characters', 'rule' => 'password_min'],
    'auth.password.requireLowercase' => $tf,
    'auth.password.requireNumber'   => $tf,
    'auth.password.requireSpecial'  => $tf,
    'auth.password.requireUppercase' => $tf,
    'auth.password.selfAdd'         => $oz,
    'auth.passwordReset.tokenExpiry' => $int(5, 10080, 'minutes'),
    'auth.rateLimit.maxAttempts'    => $int(1, 10000, 'tries'),
    'auth.rateLimit.maxAttemptsByUsername' => $int(1, 10000, 'tries'),
    'auth.rateLimit.windowMinutes'  => $int(1, 10080, 'minutes'),
    'auth.recaptcha.secretKey'      => $sec,
    'auth.recaptcha.siteKey'        => $sec,
    'auth.recaptcha.v3.action'      => $txt(100),
    'auth.recaptcha.v3.threshold'   => ['t' => 'decimal', 'min' => 0, 'max' => 1],
    'auth.recaptcha.version'        => $enum(['v2' => 'Version 2 (a tick box)', 'v3' => 'Version 3 (invisible)']),
    'auth.sso.createAccounts'       => $oz,
    'auth.sso.groupGate.enabled'    => $oz,
    'auth.totpEnabled'              => $tf,
    'auth.totpIssuer'               => $txt(100),
    'auth.turnstile.secretKey'      => $sec,
    'auth.turnstile.siteKey'        => $sec,
    'auth.staySignedIn.days'           => $int(0, 30, 'days'),
    'auth.twoFactor.trustedDeviceDays' => $int(1, 365, 'days'),
    'auth.twoStep.requireAdmins'    => $oz,
    // Judged by PasskeyAddress::check(), the one test of this value, in the
    // editor itself. A second rule here could disagree with it.
    'auth.webauthn.rpID'            => $txt(255),
    'auth.webauthn.rpName'          => $txt(100),

    // ── Backups ──
    'backup.offsite.alertEmail'   => $of('email'),
    'backup.offsite.destination'  => $enum(['rclone' => 'rclone', 's3' => 'Amazon S3 or similar', 'sftp' => 'SFTP']),
    'backup.offsite.enabled'      => $oz,
    'backup.offsite.keepMonthly'  => $int(1, 1000, 'copies'),
    'backup.offsite.keepWeekly'   => $int(1, 1000, 'copies'),
    'backup.offsite.rcloneRemote' => $txt(256),
    'backup.schedule.frequency'   => $enum(['off' => 'Never', 'daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month']),
    'backup.schedule.keep'        => $int(1, 1000, 'backups'),

    'branding.hidePoweredBy' => $tf,

    // ── Calendar and events ──
    'calendar.defaultView'                  => $enum(['day' => 'Day', 'week' => 'Week', 'weekdays' => 'Weekdays only', 'weekend' => 'Weekend', 'month' => 'Month', 'year' => 'Year', 'list' => 'List']),
    'calendar.enabled'                      => $tf,
    'calendar.publicSubmit.allowAnonymous'  => $tf,
    'calendar.publicSubmit.enabled'         => $tf,
    'calendar.publicSubmit.notifySubmitter' => $tf,
    'calendar.publicSubmit.requireCaptcha'  => $tf,
    'calendar.repeat.maxOccurrences'        => $int(1, 100000, 'dates'),
    'calendar.repeat.maxYears'              => $int(1, 100, 'years'),
    'events.registrationRetentionDays'      => $int(0, 36500, 'days'),
    'events.registrationRetentionMaxDays'   => $int(0, 36500, 'days'),
    'events.registrationRetentionRun'       => $tf,

    'capabilities.locked' => $area(),

    // ── Video ──
    'cfstream.accountID'                => $txt(100),
    'cfstream.allowedOrigins'           => $area(),
    'cfstream.apiToken'                 => $sec,
    'cfstream.customerCode'             => $txt(100),
    'cfstream.defaultRequireSignedUrls' => $tf,
    'cfstream.enabled'                  => $tf,
    'cfstream.maxUploadDurationSeconds' => $int(1, 86400, 'seconds'),
    'cfstream.signingKeyID'             => $txt(200),
    'cfstream.signingKeyPem'            => $sec,
    'cfstream.tokenTtlSeconds'          => $int(60, 2592000, 'seconds'),
    'cfstream.uploadMintPerHour'        => $int(0, 10000, 'per hour'),

    // ── Chat ──
    'chat.autoApprove'             => $tf,
    'chat.enabled'                 => $tf,
    'chat.maxBodyChars'            => $int(1, 10000, 'characters'),
    'chat.maxMsgsPerWindow'        => $int(1, 10000, 'messages'),
    'chat.profanityList'           => $area(20000),
    'chat.promptDefaultExpirySecs' => $int(1, 86400, 'seconds'),
    'chat.windowSeconds'           => $int(1, 86400, 'seconds'),

    'care.redact_after_days' => $int(0, 36500, 'days'),

    'display.dateFormat'     => $enum(['j M Y' => '5 Mar 2027', 'j F Y' => '5 March 2027', 'd/m/Y' => '05/03/2027', 'm/d/Y' => '03/05/2027', 'Y-m-d' => '2027-03-05', 'D j M Y' => 'Fri 5 Mar 2027']),
    'display.dateTimeFormat' => $enum(['j M Y H:i' => '5 Mar 2027 14:30', 'j F Y H:i' => '5 March 2027 14:30', 'j M Y g:i A' => '5 Mar 2027 2:30 PM', 'd/m/Y H:i' => '05/03/2027 14:30', 'm/d/Y g:i A' => '03/05/2027 2:30 PM', 'Y-m-d H:i' => '2027-03-05 14:30']),
    'display.timeFormat'     => $enum(['H:i' => '14:30 (24-hour clock)', 'g:i A' => '2:30 PM (12-hour clock)', 'g:ia' => '2:30pm']),

    'documents.enabled'            => $tf,
    'documents.api.maxUploadBytes' => $int(1, 1073741824, 'bytes'),
    'documents.maxFileSize'        => $int(1, 1073741824, 'bytes'),

    'errors.retentionDays'  => $int(0, 36500, 'days'),
    'exchangeRates.fetch'   => $oz,

    // ── Expenses ──
    'expenses.approvalThreshold'       => $of('decimal_money'),
    'expenses.emailNotifications'      => $tf,
    'expenses.enabled'                 => $tf,
    'expenses.followUpDays'            => $int(0, 3650, 'days'),
    'expenses.reminder.throttleHours'  => $int(1, 8760, 'hours'),
    'expenses.requireTreasuryApproval' => $tf,

    'features.darkModeEnabled'    => $tf,
    'features.timezoneAwareness'  => $tf,
    'feeds.maxEventsPerFeed'      => $int(1, 1000000, 'events', true),
    'forms.allowPublic'           => $tf,
    'forms.enabled'               => $tf,
    'forms.responseRetentionDays' => $int(0, 36500, 'days'),

    // ── Places ──
    'geo.autoGeocode'          => $tf,
    'geo.addressSuggest'       => $tf,
    'auth.ssoGroups.installationAllowed' => $tf,
    'geo.cache.retentionDays'  => $int(0, 36500, 'days'),
    'geo.google.apiKey'        => $sec,
    'geo.nominatim.lastCallAt' => $txt(100),

    // ── Giving ──
    'giving.charityName'              => $txt(255),
    'giving.charityNumber'            => $txt(100),
    'giving.countRequiresTwoCounters' => $tf,
    'giving.enabled'                  => $oz,
    'giving.hmrcRef'                  => $txt(100),
    'giving.online.maxGift'           => $int(1, 2147483647),
    'giving.reconcile.toleranceDays'  => $int(0, 365, 'days'),
    'giving.retention.confirmed'      => $tf,
    'giving.retention.confirmedOn'    => $txt(40),
    'giving.retention.countryCode'    => $txt(2),
    'giving.retention.hold'           => $tf,
    'giving.retention.maxYears'       => $int(0, 50, 'years'),
    'giving.retention.scope'          => $enum(['receipted' => 'Only gifts with a tax receipt', 'all' => 'Every gift'], true),
    'giving.retention.taxReceipts'    => $txt(40),
    'giving.retention.yearEnd'        => $txt(10),
    'giving.retention.years'          => $int(1, 50, 'years', true),
    'giving.statements.batchPerRun'   => $int(1, 10000, 'statements'),
    'giving.statements.emailSubject'  => $txt(200),

    // ── Hymn search ──
    'hymns.remote.apiKey'   => $sec,
    'hymns.remote.baseUrl'  => $https,
    'hymns.remote.cacheTtl' => $int(0, 31536000, 'seconds'),
    'hymns.remote.enabled'  => $tf,
    'hymns.remote.host'     => $of('hostname'),

    'i18n.defaultLocale' => $of('locale'),
    'i18n.enabled'       => $tf,

    'invites.default_expiry_days' => $int(1, 90, 'days'),
    'invites.default_role'        => $of('role'),
    'invites.enabled'             => $oz,

    // ── E-mail ──
    'mail.defaultFromAddress'            => $of('email'),
    'mail.defaultFromName'               => $txt(255),
    'mail.defaultReplyTo'                => $of('email'),
    'mail.fallbackProvider'              => $enum(['ms365' => 'Microsoft 365', 'google' => 'Google', 'smtp' => 'Our own mail server (SMTP)'], true),
    'mail.google.delegateUser'           => $of('email'),
    'mail.google.serviceAccountKeyFile'  => $sec,
    'mail.limit.perHour'                 => $int(0, 1000000, 'per hour', true),
    'mail.log.retentionDays'             => $int(1, 36500, 'days'),
    'mail.ms365.saveToSentItems'         => $tf,
    'mail.ms365.sharedMailbox'           => $of('email'),
    'mail.ms365.sharedMailboxName'       => $txt(255),
    'mail.provider'                      => $enum(['ms365' => 'Microsoft 365', 'google' => 'Google', 'smtp' => 'Our own mail server (SMTP)']),
    'mail.queue.holdDays'                => $int(1, 365, 'days'),
    'mail.queue.keepFailedDays'          => $int(1, 365, 'days'),
    'mail.queue.maxAgeHours'             => $int(1, 720, 'hours'),
    'mail.queue.retryHours'              => $int(1, 720, 'hours'),
    'mail.sendFromSharedMailbox'         => $tf,
    'mail.smtp.certCheck'                => $txt(200),
    'mail.smtp.certCheckOffAt'           => $txt(100),
    'mail.smtp.host'                     => $of('hostname'),
    'mail.smtp.password'                 => $sec,
    'mail.smtp.port'                     => $int(1, 65535),
    'mail.smtp.security'                 => $enum(['starttls' => 'STARTTLS (usually port 587)', 'tls' => 'TLS (usually port 465)']),
    'mail.smtp.username'                 => $txt(255),
    'mail.useGraphAPI'                   => $tf,
    'maintenance.cronToken'              => $sec,

    'milestones.digest_enabled'    => $oz,
    'milestones.digest_recipients' => $of('role_list'),
    'milestones.enabled'           => $oz,

    'monitoring.enabled'     => $oz,
    'monitoring.environment' => $txt(100),
    'monitoring.sampleRate'  => ['t' => 'decimal', 'min' => 0, 'max' => 1],
    'monitoring.sentryDsn'   => $sec,

    'multisite.detectionMode' => $enum(['session' => 'session', 'path' => 'path', 'subdomain' => 'subdomain']),
    'multisite.enabled'       => $tf,

    // ── Newsletter ──
    'newsletter.batchPerHour'       => $int(1, 1000000, 'per hour'),
    'newsletter.enabled'            => $oz,
    'newsletter.fromAddress'        => $of('email'),
    'newsletter.fromName'           => $txt(255),
    'newsletter.mailermatt.apiKey'  => $sec,
    'newsletter.mailermatt.baseUrl' => $https,
    'newsletter.provider'           => $txt(50),
    'newsletter.trackClicks'        => $oz,
    'newsletter.trackOpens'         => $oz,

    'noticeboard.alertMode'       => $enum(['A' => 'Pop-up held overnight; weekly e-mail on Monday at 7 am', 'B' => 'Pop-up at once; weekly e-mail on Friday afternoon', 'C' => 'Pop-up held overnight; each member chooses their e-mail day']),
    'noticeboard.alertModeLocked' => $oz,
    'noticeboard.autoEventsAllowed' => $oz,
    'noticeboard.enabled'         => $tf,
    'noticeboard.eventCardMode'   => $enum(['generated' => 'Make a plain card from the event', 'needs-poster' => 'Only send events that have a poster or video']),
    'noticeboard.foyer.permitted' => $txt(40),
    'noticeboard.foyer.shows'     => $txt(40),
    'noticeboard.sendEventRuleLimit' => $enum(['event-editor' => 'Anybody who can edit the event', 'manager-of-both' => 'Managers of both the event and the board', 'administrator' => 'Administrators only']),
    'noticeboard.suggestRule'     => $enum(['nobody' => 'Nobody', 'permission' => 'Only people with the suggest permission', 'members' => 'Every member who can see the board']),
    'noticeboard.suggestRuleLimit' => $enum(['members' => 'Every member who can see the board', 'permission' => 'Only people with the suggest permission', 'nobody' => 'Nobody']),
    'noticeboard.sendEventRule'   => $enum(['manager-of-both' => 'Managers of both the event and the board', 'event-editor' => 'Anybody who can edit the event', 'administrator' => 'Administrators only']),
    'noticeboard.upload.maxBytes' => $int(1, 1073741824, 'bytes'),

    'notifications.allowEmail'       => $tf,
    'notifications.allowSMS'         => $tf,
    'notifications.digestDay'        => $enum(['monday' => 'Monday', 'tuesday' => 'Tuesday', 'wednesday' => 'Wednesday', 'thursday' => 'Thursday', 'friday' => 'Friday', 'saturday' => 'Saturday', 'sunday' => 'Sunday']),
    'notifications.digestEnabled'    => $tf,
    'notifications.enableDigestMode' => $tf,
    'notifications.senderName'       => $txt(255),

    'offboarding.enabled'           => $oz,
    'offboarding.erasureMode'       => $enum(['on_request' => 'Wait for an administrator to approve it', 'after_undo_window' => 'Erase by itself once the undo period has passed']),
    'offboarding.undo_window_days'  => $int(0, 3650, 'days'),

    'org.address.city'        => $txt(255),
    'org.address.countryCode' => $txt(2),
    'org.address.line1'       => $txt(255),
    'org.address.line2'       => $txt(255),
    'org.address.postcode'    => $txt(50),
    'org.address.region'      => $txt(255),
    'org.currency'            => $txt(3),
    'org.latitude'            => $txt(40),
    'org.longitude'           => $txt(40),
    'org.what3words'          => $txt(100),

    // ── Payments ──
    'payments.enabled'                   => $oz,
    'payments.gocardless.token'          => $sec,
    'payments.gocardless.webhookSecret'  => $sec,
    'payments.paypal.clientId'           => $sec,
    'payments.paypal.mode'               => $enum(['sandbox' => 'Practice (no real money)', 'live' => 'Real payments']),
    'payments.paypal.secret'             => $sec,
    'payments.paypal.webhookId'          => $txt(200),
    'payments.provider'                  => $enum(['stripe' => 'Stripe', 'paypal' => 'PayPal', 'gocardless' => 'GoCardless']),
    'payments.stripe.publishable'        => $txt(255),
    'payments.stripe.secret'             => $sec,
    'payments.stripe.webhookSecret'      => $sec,
    'payments.test_mode'                 => ['t' => 'bool', 'spell' => ['1', '0'], 'rule' => 'going_live'],

    // ── Photos ──
    'photos.defaultVisibility' => $enum(['public' => 'Everybody, including visitors', 'volunteers' => 'Volunteers and above', 'staff' => 'Staff and above', 'admin_only' => 'Administrators only']),
    'photos.enabled'           => $oz,
    'photos.maxUploadMb'       => $int(1, 2048, 'MB'),

    // ── Portal ──
    'portal.alerts.cooldown_minutes'  => $int(0, 10080, 'minutes'),
    'portal.alerts.recipients'        => $of('email_list'),
    'portal.alerts.severities'        => $txt(200),
    'portal.alphaAccessRoles'         => $txt(500),
    'portal.backups.alert_recipients' => $of('email_list'),
    'portal.backups.max_age_hours'    => $int(1, 8760, 'hours'),
    'portal.betaAccessRoles'          => $txt(500),
    'portal.demo_mode.enabled'        => $oz,
    'portal.devAccessRoles'           => $txt(500),
    'portal.first_run.dismissed'      => $oz,
    'portal.first_run.steps.choose_apps'        => $oz,
    'portal.first_run.steps.email_delivery'     => $oz,
    'portal.first_run.steps.first_announcement' => $oz,
    'portal.first_run.steps.invite_users'       => $oz,
    'portal.first_run.steps.retention_cron'     => $oz,
    'portal.first_run.steps.site_branding'      => $oz,
    'portal.first_run.steps.test_backup'        => $oz,
    'portal.gatekeeper.enabled'                 => $tf,
    'portal.headers.coop'               => $enum(['same-origin' => 'same-origin', 'same-origin-allow-popups' => 'same-origin-allow-popups', 'unsafe-none' => 'unsafe-none'], true),
    'portal.headers.corp'               => $enum(['same-origin' => 'same-origin', 'same-site' => 'same-site', 'cross-origin' => 'cross-origin'], true),
    'portal.headers.permissions_policy' => $of('header_line'),
    'portal.headers.referrer_policy'    => $enum(['no-referrer' => 'no-referrer', 'no-referrer-when-downgrade' => 'no-referrer-when-downgrade', 'origin' => 'origin', 'origin-when-cross-origin' => 'origin-when-cross-origin', 'same-origin' => 'same-origin', 'strict-origin' => 'strict-origin', 'strict-origin-when-cross-origin' => 'strict-origin-when-cross-origin', 'unsafe-url' => 'unsafe-url'], true),
    'portal.headers.strict_transport_security' => $of('header_line'),
    'portal.headers.x_frame_options'    => $enum(['SAMEORIGIN' => 'SAMEORIGIN', 'DENY' => 'DENY'], true),
    'portal.i18n.minimum_coverage_for_switcher' => ['t' => 'decimal', 'min' => 0, 'max' => 1],
    'portal.industry'                   => $txt(100),
    'portal.installed_version'          => $txt(100),
    'portal.schema_newest'              => $txt(255),
    'portal.maintenance.active'         => $oz,
    'portal.emergency.active'           => $oz,
    'portal.maintenance.message'        => $area(),
    'portal.qr.cuercode.api_endpoint'   => $https,
    'portal.qr.cuercode.api_key'        => $sec,
    'portal.qr.provider'                => $enum(['local' => 'The portal draws them itself', 'cuercode' => 'CuerCode']),
    'portal.rollout.pilot_mode'         => $oz,
    'portal.sabbath.bypass_critical'    => $oz,
    'portal.sabbath.enabled'            => $oz,
    'portal.sabbath.end_offset_minutes'   => $int(-720, 720, 'minutes'),
    'portal.sabbath.location_lat'       => ['t' => 'decimal', 'min' => -90, 'max' => 90, 'empty' => true],
    'portal.sabbath.location_lng'       => ['t' => 'decimal', 'min' => -180, 'max' => 180, 'empty' => true],
    'portal.sabbath.method'             => $enum(['fixed' => 'Fixed times', 'sunset' => 'Sunset where we are']),
    'portal.sabbath.start_offset_minutes' => $int(-720, 720, 'minutes'),
    'portal.sabbath.timezone'           => $of('timezone'),
    'portal.signin.notice'              => $area(),
    'portal.support.email'              => $of('email'),
    'portal.tours.welcome_active'       => $oz,
    'portal.trustedProxies'             => $of('cidr_list'),
    'portal.trustedProxyHeader'         => $enum(['x-forwarded-for' => 'X-Forwarded-For', 'cf-connecting-ip' => 'CF-Connecting-IP (Cloudflare)']),
    'portal.upgrade.automatic'          => $oz,
    'portal.upgrade.backup.enabled'     => $oz,
    'portal.upgrade.backup.keep_last_n' => $int(1, 1000, 'backups'),
    'portal.upgrade.fresh_required_below' => $txt(50),
    'portal.upgrade.require_hostname_confirm' => $oz,

    // ── Prayer requests ──
    'prayer-requests.allowAnonymous'        => $tf,
    'prayer-requests.allowCongregationFeed' => $tf,
    'prayer-requests.allowTestimony'        => $tf,
    'prayer-requests.autoAssign'            => $tf,
    'prayer-requests.enabled'               => $tf,
    'prayer-requests.notifyOnAssign'        => $tf,
    'prayer-requests.requireModeration'     => $tf,

    'preachingplan.enabled' => $tf,

    // ── Privacy ──
    'privacy.allowAccountDelete'      => $tf,
    'privacy.contactEmail'            => $of('email'),
    'privacy.contactPerson'           => $txt(255),
    'privacy.controllerName'          => $txt(255),
    'privacy.cookieBannerEnabled'     => $tf,
    'privacy.dataRetentionDays'       => $int(0, 36500, 'days'),
    'privacy.erasureContact'          => $of('email'),
    'privacy.financialRetentionYears' => $int(0, 100, 'years'),
    'privacy.networkAddressDays'      => $int(0, 36500, 'days'),
    'privacy.outside.gravatar'        => $txt(40),
    'privacy.outside.memberMap'       => $txt(40),
    'privacy.outside.providerPhoto'   => $txt(40),
    'privacy.policyURL'               => $of('url_or_path'),

    // ── Product ──
    'product.name'         => $txt(120),
    'product.publisher'    => $txt(255),
    'product.publisherUrl' => $of('url_or_path'),
    'product.tagline'      => $txt(255),

    'public.door.testCopies.permitted' => $txt(40),
    'public.events.copiedRule'         => $txt(40),
    'public.events.noEndListedFor'     => $txt(40),
    'public.frame.permitted'           => $txt(40),
    'public_landing.show_countdown'    => $oz,
    'public_landing.show_qr'           => $oz,

    // ── Push ──
    'push.contact'               => $txt(255),
    'push.enabled'               => $tf,
    'push.endpointHostAllowlist' => ['t' => 'hostname_list', 'maxItems' => 20],
    'push.golive.auto'           => $tf,
    'push.reminders.broadcast'   => $tf,
    'push.ttl.golive'            => $int(0, 2419200, 'seconds'),
    'push.ttl.reminder'          => $int(0, 2419200, 'seconds'),
    'push.vapidPrivateKey'       => $sec,
    'push.vapidPublicKey'        => $txt(255),

    'reading_plans.daily_reminder' => $oz,

    'recordings.enabled'        => $oz,
    'recordings.max_upload_mb'  => $int(1, 10240, 'MB'),
    'recordings.podcast_author' => $txt(255),
    'reminders.enabled'         => $oz,
    'reports.builder.maxRows'   => $int(1, 1000000, 'rows'),
    'reports.builder.pageSize'  => $int(1, 1000, 'rows'),
    'reports.enabled'           => $tf,

    'resources.default_buffer' => $int(0, 240, 'minutes'),
    'resources.lookahead_days' => $int(1, 3650, 'days'),
    'resources.dayList.mode'    => $enum(['times' => 'Taken times only', 'title' => 'Taken times and what each booking is for', 'who' => 'Taken times and who booked']),
    'resources.dayList.orgMode' => $enum(['times' => 'Taken times only', 'title' => 'Taken times and what each booking is for', 'who' => 'Taken times and who booked'], true),

    'rota.allow_open_swap'        => $oz,
    'rota.reminder_days_before'   => $int(0, 365, 'days'),
    'rota.reminders_enabled'      => $oz,
    'rota.swap.maxOpenPerDuty'    => $int(1, 1000, 'requests'),
    'rota.swap.maxRequestsPerDay' => $int(1, 10000, 'requests'),

    'safeguarding.dbs_renewal_warning_days'      => $int(0, 3650, 'days'),
    'safeguarding.dbs_required_for_coordinators' => $oz,

    'service_plans.public_share.enabled' => $tf,

    // ── The site ──
    'site.allowAiIndexing'    => $tf,
    'site.allowIndexing'      => $tf,
    'site.brandLogoURL'       => $of('url_or_path'),
    'site.copyrightOrg'       => $txt(255),
    'site.copyrightStartYear' => $int(1900, 2100, '', true),
    'site.defaultFromEmail'   => $of('email'),
    'site.footerText'         => $area(),
    'site.name'               => $txt(255),
    'site.replyToEmail'       => $of('email'),
    'site.tagline'            => $txt(255),
    'site.timezoneKeptAt'     => $txt(40),
    'site.url'                => $of('portal_url'),

    'small-groups.directory_visible' => $oz,
    'small-groups.open_enrolment'    => $oz,
    'small-groups.push_attendance'   => $oz,

    // ── Text messages ──
    'sms.aws.accessKey'       => $txt(255),
    'sms.aws.region'          => $txt(100),
    'sms.aws.secret'          => $sec,
    'sms.dailyCap'            => $int(0, 1000000, 'per day'),
    'sms.enabled'             => $oz,
    'sms.fromNumber'          => $txt(50),
    'sms.messagebird.apiKey'  => $sec,
    'sms.provider'            => $enum(['twilio' => 'Twilio', 'messagebird' => 'MessageBird', 'aws' => 'Amazon Web Services']),
    'sms.twilio.sid'          => $txt(255),
    'sms.twilio.token'        => $sec,

    'tasks.enabled'                => $tf,
    'tasks.reminder_lookback_days' => $int(0, 3650, 'days'),
    'tasks.reminders_enabled'      => $oz,

    // ── Transcription ──
    'transcription.assemblyai.apiKey' => $sec,
    'transcription.batchSize'         => $int(1, 1000, 'recordings'),
    'transcription.enabled'           => $oz,
    'transcription.language'          => $txt(20),
    'transcription.local.binPath'     => $txt(500),
    'transcription.local.modelPath'   => $txt(500),
    'transcription.monthCapPence'     => $int(0, 100000000, 'pence'),
    'transcription.openai.apiKey'     => $sec,
    'transcription.openai.model'      => $txt(120),
    'transcription.provider'          => $enum(['openai' => 'OpenAI', 'assemblyai' => 'AssemblyAI', 'local' => 'A program on our own server']),
    'transcription.retentionDays'     => $int(0, 36500, 'days'),

    // ── Translation ──
    'translation.anthropic.apiKey' => $sec,
    'translation.anthropic.model'  => $txt(120),
    'translation.deepl.apiKey'     => $sec,
    'translation.enabled'          => $oz,
    'translation.google.apiKey'    => $sec,
    'translation.libre.apiKey'     => $sec,
    'translation.libre.baseUrl'    => $of('url_local_ok'),
    'translation.monthCallCap'     => $int(0, 100000, 'requests'),
    'translation.monthCapPence'    => $int(0, 100000000, 'pence'),
    'translation.openai.apiKey'    => $sec,
    'translation.openai.model'     => $txt(120),
    'translation.provider'         => $enum(['anthropic' => 'Anthropic (Claude)', 'openai' => 'OpenAI', 'google' => 'Google', 'deepl' => 'DeepL', 'libre' => 'LibreTranslate']),


    // ── UK government services (D-291) ──
    'ukgov.bankHolidays.enabled'  => $oz,
    'ukgov.bankHolidays.withheld' => $oz,
    'ukgov.govUkSearch.enabled'  => $oz,
    'ukgov.govUkSearch.withheld' => $oz,
    'ukgov.govUkContent.enabled'  => $oz,
    'ukgov.govUkContent.withheld' => $oz,
    'ukgov.osNames.enabled'  => $oz,
    'ukgov.osNames.withheld' => $oz,
    'ukgov.osPlaces.enabled'  => $oz,
    'ukgov.osPlaces.withheld' => $oz,
    'ukgov.osPlaces.shareWithOrganisations' => $oz,
    'user_reminders.enabled' => $oz,

    // ── The Adventist church organisation list (D-298) ──
    'churchlist.adventist.enabled'  => $oz,
    'churchlist.adventist.withheld' => $oz,
    'our-place.enabled'              => $oz,

    // ── The Catholic liturgical calendar (D-299) ──
    'litcal.catholic.withheld'      => $oz,

    // ── Venues ──
    'venues.calendar_default_venue' => $int(0, 2147483647),
    'venues.enabled'                => $oz,
    'venues.invoice_due_lead_days'  => $int(0, 3650, 'days'),
    'venues.maxFileSize'            => $int(1, 1073741824, 'bytes'),
    'venues.reminder_roles'         => $txt(1000),
    'venues.reminders_enabled'      => $oz,
    'venues.renewal_lead_days'      => $int(0, 3650, 'days'),
    'venues.unagreed_lead_days'     => $int(0, 3650, 'days'),

    'visitors.followup_initial_days'            => $int(0, 3650, 'days'),
    'visitors.public_capture_enabled'           => $oz,
    'visitors.public_capture_needs_robot_check' => $oz,

    'w3w.apiKey'  => $sec,
    'w3w.enabled' => $tf,

    // ── Webhooks ──
    'webhooks.anyPort'               => $txt(10),
    'webhooks.enabled'               => $tf,
    'webhooks.maxRetries'            => $int(0, 100, 'tries'),
    'webhooks.payload.retentionDays' => $int(0, 36500, 'days'),
    'webhooks.timeout'               => $int(1, 120, 'seconds'),

    'workflows.admin_override'        => $oz,
    'workflows.announcements.enabled' => $tf,
    'workflows.notify_email'          => $oz,

    'worship.ccli_account_number'   => $txt(100),
    'worship.enabled'               => $tf,
    'worship.song_verse_separator'  => $of('regex'),

    // ── Zoom ──
    'zoom.clientID'      => $txt(255),
    'zoom.clientSecret'  => $sec,
    'zoom.enabled'       => $oz,
    'zoom.mode'          => $enum(['org' => 'One Zoom account for the organisation', 'user' => 'Each person connects their own']),
    'zoom.webhookSecret' => $sec,
    // ── Microsoft Teams (no keys of its own: it uses the Microsoft sign-in app's) ──
    'teams.enabled'      => $oz,
    // ── Linking files from OneDrive and Google Drive (D-253) ──
    'fileLinks.enabled'                => $oz,
    'fileLinks.microsoft.clientID'     => $txt(255),
    'fileLinks.microsoft.clientSecret' => $sec,
    'fileLinks.microsoft.tenant'       => $txt(255),
    'fileLinks.google.clientID'        => $txt(255),
    'fileLinks.google.clientSecret'    => $sec,
    'fileLinks.google.apiKey'          => $txt(255),
    'fileLinks.google.appID'           => $txt(255),
    'fileLinks.mode'                   => $enum(['links' => 'Pasted web addresses only', 'named' => 'Their own files and named libraries', 'wide' => 'Wider reading (with a warning)']),
    'fileLinks.wideAcknowledged'       => $oz,
    'fileLinks.orgMode'                => $enum(['links' => 'Pasted web addresses only', 'named' => 'Their own files and named libraries', 'wide' => 'Wider reading (with a warning)'], true),
    // ── Chat alerts (channels live in tblChatAlertChannel, not in settings) ──
    'chatAlerts.enabled' => $oz,
    // ── WhatsApp public messages ──
    'whatsapp.selfApprove' => $oz,

    'activityLog.cleanedThrough' => $txt(100),
];

// ── Families: a key not named above takes the first family it matches. ──
// The app switches are spelt the way each app's own seed spells them.
$families = [
    ['/^api\..+\.enabled$/i', $tf],
    ['/^(announcements|approvals|discipleship|leadership|salvation)\.enabled$/i', $tf],
    ['/^(api-docs|care|directory|praise|projects|reading_plans|resources|rota|service_plans|small-groups|user_reminders|visitors|workflows|livestream)\.enabled$/i', $oz],
    ['/^kids\.enabled$/i', $tf],
    ['/\.displayIcon$/i', ['t' => 'icon_class']],
    ['/\.brandColor$/i', ['t' => 'hex_colour']],
    ['/\.displayName$/i', $txt(100)],
    ['/(^|\.)cron_token$/i', $sec],
    ['/^api\.keys?\./i', $txt(500)],
];

// Settings nothing in the portal reads (#1241). Never on a topic page; shown
// under Advanced with a note saying so.
$unused = [
    'auth.totpEnabled', 'auth.method', 'auth.allowGoogleLogin', 'auth.allowMS365Login', 'auth.allowWordPressLogin',
    'auth.ms365.tenantOnly', 'care.redact_after_days', 'forms.responseRetentionDays',
    'calendar.publicSubmit.notifySubmitter', 'features.darkModeEnabled', 'features.timezoneAwareness',
    'giving.hmrcRef', 'i18n.enabled', 'mail.sendFromSharedMailbox', 'mail.useGraphAPI',
    'notifications.allowEmail', 'notifications.allowSMS', 'notifications.enableDigestMode', 'notifications.senderName',
    'portal.rollout.pilot_mode', 'reading_plans.daily_reminder', 'site.footerText', 'webhooks.maxRetries',
    'preachingplan.enabled', 'notifications.digestEnabled', 'notifications.digestDay',
];

// ── The topic pages. ──
// Each field: the setting's key, the question a person is asked, and
// optionally a line of help. `app` on a section hides the whole section while
// that app is switched off. `links` are places that have their own page.
$f = static fn (string $key, string $q, string $help = ''): array => ['key' => $key, 'q' => $q, 'help' => $help];
$l = static fn (string $route, string $label, string $help = ''): array => ['route' => $route, 'label' => $label, 'help' => $help];

$topics = [
    'church' => ['title' => 'Our church', 'icon' => 'fa-solid fa-church',
        'intro' => 'The name people see and how the portal presents itself.',
        'sections' => [
            ['title' => 'Name and look', 'fields' => [
                $f('site.copyrightStartYear', 'Which year does the copyright line start from?'),
                $f('branding.hidePoweredBy', 'Hide the "Powered by" line at the bottom of pages?'),
            ], 'links' => [
                $l('admin/sites', 'Our church\'s name', 'The name at the top of every page is changed with the organisation\'s other details.'),
                $l('admin/settings/organisation', 'Address, country, currency and support e-mail', 'These have their own page.'),
            ]],
            ['title' => 'Dates and times', 'fields' => [
                $f('display.dateFormat', 'How should dates be written?', 'Only some pages follow this. Many write dates their own way.'),
                $f('display.timeFormat', 'How should times be written?'),
                $f('display.dateTimeFormat', 'How should a date and time together be written?', 'Only some pages follow this. Many write them their own way.'),
                $f('i18n.defaultLocale', 'Which language do people see if their web browser does not ask for one we have?', 'A person\'s own choice comes first, then the language their web browser asks for.'),
            ]],
            ['title' => 'Search engines', 'fields' => [
                $f('site.allowIndexing', 'May search engines such as Google list the portal?'),
                $f('site.allowAiIndexing', 'May AI companies read the portal to train or answer questions?'),
            ]],
        ]],
    'people' => ['title' => 'People and signing in', 'icon' => 'fa-solid fa-user-lock',
        'intro' => 'Passwords, two-step sign-in and how new people join.',
        'sections' => [
            ['title' => 'Passwords', 'fields' => [
                $f('auth.password.minLength', 'How short may a password be?', 'Longer is safer. 12 is a good answer.'),
                $f('auth.password.maxLength', 'How long may a password be?'),
                $f('auth.password.requireUppercase', 'Must a password have a capital letter?'),
                $f('auth.password.requireLowercase', 'Must a password have a small letter?'),
                $f('auth.password.requireNumber', 'Must a password have a number?'),
                $f('auth.password.requireSpecial', 'Must a password have a symbol, such as ! or ?'),
                $f('auth.passwordReset.tokenExpiry', 'How long does a "forgot my password" link work?'),
                $f('auth.password.selfAdd', 'May someone who signs in with Microsoft or Google add a password too?'),
            ]],
            ['title' => 'Two-step sign-in', 'fields' => [
                $f('auth.twoStep.requireAdmins', 'Must administrators use a second step (a code from their phone)?'),
                $f('auth.twoFactor.trustedDeviceDays', 'How long may a trusted computer skip the code?'),
                $f('auth.totpIssuer', 'What name should the phone app show for our codes?'),
            ]],
            ['title' => 'Joining and the sign-in page', 'fields' => [
                $f('auth.sso.createAccounts', 'May someone new get an account by signing in with Microsoft or Google?'),
                $f('portal.signin.notice', 'Is there a message to show on the sign-in page?', 'Leave it empty for none.'),
                $f('portal.tours.welcome_active', 'Show new people a short tour the first time they sign in?'),
            ], 'links' => [
                $l('admin/roles', 'Who may do what (roles)'),
                $l('admin/users', 'People and their accounts'),
            ]],
            ['title' => 'Invitations', 'app' => 'invites', 'fields' => [
                $f('invites.default_expiry_days', 'How long does an invitation link work?', 'This is the usual length. It can be changed for each invitation.'),
            ]],
        ]],
    'calendar' => ['title' => 'Calendar and rotas', 'icon' => 'fa-solid fa-calendar-days',
        'intro' => 'Events, the public calendar, rotas and room bookings.',
        'sections' => [
            ['title' => 'Calendar', 'app' => 'calendar', 'fields' => [
                $f('calendar.defaultView', 'Which view does the calendar open in?'),
                $f('public_landing.show_qr', 'Show a QR code on an event\'s public page?'),
                $f('public_landing.show_countdown', 'Show a countdown on an event\'s public page?'),
            ]],
            ['title' => 'Events suggested by visitors', 'app' => 'calendar', 'fields' => [
                $f('calendar.publicSubmit.enabled', 'Switch on the "suggest an event" form?', 'No switches the form off for everybody, members included.'),
                $f('calendar.publicSubmit.allowAnonymous', 'May they suggest one without signing in?', 'They are still asked for their name.'),
                $f('calendar.publicSubmit.requireCaptcha', 'Ask them to prove they are not a robot?', 'If this is Yes and no robot check has been set up, only signed-in members can use the form.'),
            ]],
            ['title' => 'Rotas', 'app' => 'rota', 'fields' => [
                $f('rota.allow_open_swap', 'May someone ask anybody at all to swap a duty with them?'),
                $f('rota.reminders_enabled', 'Remind people before their duty?'),
                $f('rota.reminder_days_before', 'How many days before?'),
            ]],
            ['title' => 'Room and equipment bookings', 'app' => 'resources', 'fields' => [
                $f('resources.default_buffer', 'When we add a new room or item, how much time should we suggest leaving between bookings?', 'This is only the figure filled in for you. Each room or item has its own, and existing ones do not change.'),
                $f('resources.lookahead_days', 'How many days of upcoming bookings should a room or item\'s page list?', 'It does not limit how far ahead people can book.'),
            ]],
            ['title' => 'Venues we hire', 'app' => 'venues', 'fields' => [
                $f('venues.reminders_enabled', 'Send reminders about venue agreements, invoices and unconfirmed bookings?'),
                $f('venues.renewal_lead_days', 'How long before an agreement ends should we be reminded?'),
                $f('venues.invoice_due_lead_days', 'How long before an invoice is due should we be reminded?'),
                $f('venues.unagreed_lead_days', 'How long before a booking that has not been confirmed should we be warned?'),
            ]],
        ]],
    'communication' => ['title' => 'E-mails and messages', 'icon' => 'fa-solid fa-envelope',
        'intro' => 'What the portal sends to people, and when.',
        'sections' => [
            ['title' => 'Reminders', 'fields' => [
                $f('user_reminders.enabled', 'Send the portal\'s automatic reminders?', 'No stops all of these at once: rota reminders, task reminders, the list of birthdays and anniversaries, and reminders to approve expense claims.'),
            ], 'links' => [
                $l('admin/integrations/email', 'How the portal sends e-mail', 'The mail account, the sender and the server have their own page.'),
            ]],
            ['title' => 'Tasks', 'app' => 'tasks', 'fields' => [
                $f('tasks.reminders_enabled', 'Remind people about their tasks?'),
                $f('tasks.reminder_lookback_days', 'If a reminder was missed, how many days late may it still go?'),
            ]],
            ['title' => 'Birthdays and anniversaries', 'app' => 'milestones', 'fields' => [
                $f('milestones.digest_enabled', 'E-mail a list of that day\'s birthdays and anniversaries?'),
                $f('milestones.digest_recipients', 'Which roles should get that list?', 'Short names of roles, separated by commas, for example treasurer, care_team. Only people who hold one of those roles get it. Leave it empty to send it to nobody.'),
            ]],
            ['title' => 'Prayer requests', 'app' => 'prayer-requests', 'fields' => [
                $f('prayer-requests.allowAnonymous', 'May people send a prayer request without their name?'),
                $f('prayer-requests.allowCongregationFeed', 'May a request be shared with the whole congregation?'),
                $f('prayer-requests.allowTestimony', 'May we record how a prayer was answered?', 'The person looking after prayer requests writes it in when they mark a request as answered.'),
                $f('prayer-requests.requireModeration', 'Must someone check a request before others can see it?'),
                $f('prayer-requests.autoAssign', 'Give new requests to someone on the prayer team automatically?'),
                $f('prayer-requests.notifyOnAssign', 'E-mail the person a request is given to?'),
            ]],
            ['title' => 'Text messages', 'app' => 'sms', 'fields' => [
                $f('sms.dailyCap', 'What is the most texts we will send in one day?'),
            ]],
            ['title' => 'Approvals', 'app' => 'workflows', 'fields' => [
                $f('workflows.notify_email', 'E-mail people when something is waiting for their approval?'),
                $f('workflows.admin_override', 'May an administrator approve on someone else\'s behalf?'),
            ]],
        ]],
    'privacy' => ['title' => 'Privacy', 'icon' => 'fa-solid fa-shield-halved',
        'intro' => 'What people are told about their information, and what they may do with it.',
        'sections' => [
            ['title' => 'What people can do', 'fields' => [
                $f('privacy.allowAccountDelete', 'May people ask for their own account to be deleted?'),
                $f('privacy.cookieBannerEnabled', 'Show the notice about cookies?'),
            ]],
            ['title' => 'Who to ask', 'fields' => [
                $f('privacy.erasureContact', 'Which e-mail address should data protection questions go to?'),
                $f('privacy.policyURL', 'Do we have our own privacy policy page?', 'Its web address. Leave it empty to use the portal\'s own page.'),
            ], 'links' => [
                $l('admin/settings/privacy-contact', 'Who is responsible for personal data'),
                $l('admin/maintenance/retention', 'How long the portal keeps things'),
                $l('admin/settings/attendance', 'Attendance counts and how long details are kept'),
            ]],
            ['title' => 'Safeguarding checks', 'fields' => [
                $f('safeguarding.dbs_required_for_coordinators', 'Must coordinators have a current DBS check?', 'If Yes, somebody without one loses their access as a coordinator.'),
                $f('safeguarding.dbs_renewal_warning_days', 'How long before a DBS check runs out should it be marked as expiring soon?', 'It is marked on the safeguarding pages. No e-mail is sent.'),
            ]],
        ]],
    'apps' => ['title' => 'Apps', 'icon' => 'fa-solid fa-grip',
        'intro' => 'Settings for the parts of the portal that are switched on. A part that is switched off shows nothing here.',
        'sections' => [
            ['title' => 'Switching parts on and off', 'fields' => [], 'links' => [
                $l('admin/apps', 'Choose which apps we use'),
            ]],
            ['title' => 'Expense claims', 'app' => 'expenses', 'fields' => [
                $f('expenses.requireTreasuryApproval', 'Must the treasurer also approve large claims?', 'Large means over the amount in the next question, or in another currency.'),
                $f('expenses.approvalThreshold', 'Above what amount must the treasurer also approve a claim?'),
                $f('expenses.emailNotifications', 'E-mail people as their claim moves along?'),
                $f('expenses.followUpDays', 'When a claim has been paid, how many working days should we tell people to wait before asking where the money is?', 'This number is written into the e-mail that says the claim has been paid. It sends nothing by itself.'),
                $f('expenses.reminder.throttleHours', 'How long should a claim wait with no decision before its approvers are reminded?', 'The same time is left between one reminder and the next.'),
            ]],
            ['title' => 'Giving', 'app' => 'giving', 'fields' => [
                $f('giving.charityName', 'What is our charity name, as it should appear on statements?'),
                $f('giving.charityNumber', 'What is our charity number?'),
                $f('giving.countRequiresTwoCounters', 'Must two people count the offering?'),
                $f('giving.reconcile.toleranceDays', 'When matching gifts to the bank, how many days apart may the dates be?'),
                $f('giving.statements.emailSubject', 'What should the subject of a giving statement e-mail say?', '{year} is replaced by the year.'),
            ]],
            ['title' => 'Visitors', 'app' => 'visitors', 'fields' => [
                $f('visitors.followup_initial_days', 'After how many days with no contact should a visitor be shown as overdue for a follow-up?'),
                $f('visitors.public_capture_enabled', 'May visitors fill in the "I came to visit" form themselves?'),
                $f('visitors.public_capture_needs_robot_check', 'Ask them to prove they are not a robot?'),
            ]],
            ['title' => 'Small groups', 'app' => 'small-groups', 'fields' => [
                $f('small-groups.directory_visible', 'Show members the list of small groups?'),
                $f('small-groups.open_enrolment', 'May people ask to join a group themselves?'),
                $f('small-groups.push_attendance', 'Count group attendance in the attendance records?', 'This only happens for a group that has been linked to a type of service.'),
            ]],
            ['title' => 'Photos', 'app' => 'photos', 'fields' => [
                $f('photos.defaultVisibility', 'Who can see a photo that is not in an album, if nobody chose?', 'Each album has its own choice of who can see it.'),
            ]],
            ['title' => 'Recordings', 'app' => 'recordings', 'fields' => [
                $f('recordings.max_upload_mb', 'How big may one recording be?'),
                $f('recordings.podcast_author', 'Whose name goes on our podcast?'),
                $f('site.tagline', 'How should our podcast be described?', 'Leave it empty to say "Recordings from" and our name.'),
            ]],
            ['title' => 'Equipment register', 'app' => 'assets', 'fields' => [
                $f('assets.public_page_enabled', 'Show a page to anyone who scans a label on our equipment?'),
                $f('assets.kiosk_enabled', 'Allow a tablet where people sign equipment out themselves?'),
                $f('assets.kiosk_auto_checkout', 'At that tablet, show a countdown and start the screen again when nobody is using it?', 'It does not sign any equipment out or in.'),
                $f('assets.reminders_enabled', 'Send reminders about servicing, insurance and warranties?'),
                $f('assets.reminder_lead_days_maintenance', 'How long before servicing is due?'),
                $f('assets.reminder_lead_days_insurance', 'How long before insurance runs out?'),
                $f('assets.reminder_lead_days_warranty', 'How long before a warranty runs out?'),
            ]],
            ['title' => 'Forms', 'app' => 'forms', 'fields' => [
                $f('forms.allowPublic', 'May a form be filled in by people who are not signed in?'),
            ]],
            ['title' => 'Worship', 'app' => 'worship', 'fields' => [
                $f('worship.ccli_account_number', 'What is our CCLI licence number?'),
            ]],
            ['title' => 'Reports', 'app' => 'reports', 'fields' => [
                $f('reports.builder.pageSize', 'How many lines should one page of a report we have built ourselves show?'),
            ]],
            ['title' => 'Leavers', 'app' => 'offboarding', 'fields' => [
                $f('offboarding.undo_window_days', 'For how many days can we undo marking someone as having left?'),
            ]],
        ]],
    'advanced' => ['title' => 'Advanced', 'icon' => 'fa-solid fa-screwdriver-wrench',
        'intro' => '', 'sections' => []],
];

// The pages an administrator can hand to a role or a named person (#1240),
// and the ONLY settings somebody handed one may change. The page name is the
// ?topic= value; "app-<app>" is that one app's section of the Apps topic.
//
// This is a list of what IS allowed. A setting added to a topic later is for
// administrators only until it is put here on purpose. Never add: anything
// about signing in or passwords, privacy or how long data is kept, money or
// spending limits, anything that makes content public or opens a form or page
// to people who are not signed in, a setting naming a role or an address mail
// goes to, a robot check, an approval or moderation rule, a secret. Nor a
// setting whose reader is a scheduled job that reads it once for every
// organisation (assets.reminders_enabled is one): one organisation's own
// answer would change what happens to all of them.
// tools/settings-delegation-selftest.php holds this list to those rules.
$delegable = [
    'church' => [
        'site.copyrightStartYear',
        'display.dateFormat', 'display.timeFormat', 'display.dateTimeFormat', 'i18n.defaultLocale',
    ],
    'calendar' => [
        'calendar.defaultView', 'public_landing.show_qr', 'public_landing.show_countdown',
        'rota.allow_open_swap', 'rota.reminders_enabled', 'rota.reminder_days_before',
        'resources.default_buffer', 'resources.lookahead_days',
        'venues.reminders_enabled', 'venues.renewal_lead_days', 'venues.invoice_due_lead_days', 'venues.unagreed_lead_days',
    ],
    'communication' => [
        'tasks.reminders_enabled', 'tasks.reminder_lookback_days',
        'prayer-requests.allowTestimony', 'prayer-requests.notifyOnAssign',
        'workflows.notify_email',
    ],
    'app-visitors'     => ['visitors.followup_initial_days'],
    'app-small-groups' => ['small-groups.open_enrolment', 'small-groups.push_attendance'],
    'app-recordings'   => ['recordings.podcast_author'],
    'app-worship'      => ['worship.ccli_account_number'],
];

return ['keys' => $keys, 'families' => $families, 'unused' => $unused, 'topics' => $topics, 'delegable' => $delegable];
