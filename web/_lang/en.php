<?php
/**
 * -----------------------------------------------------------------------------
 * English (en) Translation File 🇬🇧
 * -----------------------------------------------------------------------------
 * Baseline translation file for the portal. All user-facing strings are defined
 * here and referenced by other locale files. Keys use dot-notation style naming
 * for logical grouping (e.g. 'auth.login_title', 'nav.dashboard').
 *
 * Parameterised strings use :param syntax: 'Welcome, :name'
 * Pluralised strings use | separator: 'One item|:count items'
 * Three-form plurals: 'No items|One item|:count items'
 *
 * @package   Portal\Lang
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.7.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

return [

    // =========================================================================
    // 🧭 Navigation
    // =========================================================================
    'nav.dashboard'         => 'Dashboard',
    'nav.assets'            => 'Assets',
    'nav.admin'             => 'Admin',
    'nav.admin_dashboard'   => 'Admin Dashboard',
    'nav.error_log'         => 'Error Log',
    'nav.activity_log'      => 'Activity Log',
    'nav.user_management'   => 'User Management',
    'nav.erasure_requests'  => 'Erasure requests',
    'nav.migrations'        => 'Migrations',
    'nav.public_website'    => 'Public website',
    'nav.noticeboards'      => 'Noticeboards',
    'nav.settings'          => 'Settings',
    'nav.audit_trail'       => 'Audit Trail',
    'nav.apps'              => 'Apps',
    // The top bar's menu of every app (#822). 'nav.apps' above is the Admin
    // menu's link to /admin/apps; the two say the same word for different things.
    'nav.apps_menu'         => 'Apps',
    'nav.reports'           => 'Reports',
    'nav.workflows'         => 'Workflows',
    'nav.sms'               => 'SMS',
    'nav.transcription'     => 'Transcription',
    'nav.safeguarding'      => 'Safeguarding (DBS)',
    'nav.decision_cards'    => 'Decision Cards',
    'nav.outside_calendars' => 'Outside calendars',
    // #973: the page is called Organisations everywhere it is named in a sentence
    // ("Admin, Organisations"), so the menu says the same. The key keeps its old name.
    'nav.sites'             => 'Organisations',
    'nav.my_account'        => 'My Account',
    'nav.account_menu_of'   => 'Account menu for :name',
    'nav.notification_preferences' => 'Notification preferences',
    'nav.help_centre'       => 'Help centre',
    'dashboard.welcome_title' => 'Welcome',
    'dashboard.welcome_text'  => 'A few places worth a look in your first weeks:',
    'dashboard.welcome_getting_started' => 'Getting started: a short guide',
    'dashboard.welcome_hide'  => 'Hide this',
    'dashboard.no_apps_title' => 'No apps are switched on for you yet',
    'dashboard.no_apps_text'  => 'Your organisation has not switched on any apps that you can open.',
    'dashboard.no_apps_ask'   => 'To ask for access, write to',
    'dashboard.no_apps_ask_admin' => 'To ask for access, contact your organisation\'s administrator.',
    'error.who_to_ask_403'    => 'If you think you should have access, ask your organisation\'s administrator.',
    'error.go_back'           => 'Go back',
    'error.help_centre'       => 'Help centre',
    'error.finding_things'    => 'Finding things in the portal',
    'help.search_label'       => 'Search the help topics',
    'help.search_button'      => 'Search',
    'help.search_none'        => 'No help topics match your search.',
    'help.search_clear'       => 'Show all topics',
    'auth.trouble_signing_in' => 'Trouble signing in?',
    'account.on_this_page'    => 'On this page',
    'nav.sign_in'           => 'Sign In',
    'nav.sign_out'          => 'Sign Out',
    'nav.toggle_navigation' => 'Toggle navigation',
    'nav.toggle_dark_mode'  => 'Toggle dark mode',
    'nav.change_language'   => 'Change language',

    // 🌐 i18n meta — used by the language switcher to badge non-English
    //    locales that aren't yet at full key parity (#210).
    'i18n.partial_coverage_tooltip' => 'This language is :percent% translated. Some text will appear in English where translations are missing.',

    // =========================================================================
    // 🔐 Authentication
    // =========================================================================
    'auth.sign_in'                  => 'Sign In',
    'auth.sign_in_title'            => 'Sign In',
    'auth.username_or_email'        => 'Username or Email',
    'auth.password'                 => 'Password',
    'auth.forgot_password'          => 'Forgot your password?',
    'auth.forgot_password_title'    => 'Forgot Password',
    'auth.reset_password_title'     => 'Reset Password',
    'auth.sign_in_with_ms365'       => 'Sign in with Microsoft 365',
    'auth.sign_in_with_google'      => 'Sign in with Google',
    'auth.sign_in_with_passkey'     => 'Sign in with Passkey',
    'auth.or'                       => 'or',
    'auth.or_use_passkey'           => 'or use a passkey',
    'auth.terms_notice_heading'     => 'Welcome.',
    'auth.terms_notice'             => ':site_name is for our members and the people who help run things, so please sign in only with your own account. To keep everyone\'s information safe, the portal keeps a record of sign-ins and of what is done here.',
    'auth.password_reset_success'   => 'Your password has been updated. Please sign in.',
    // #922: shown once on the sign-in page after a session is ended because its sign-in is no longer current.
    'auth.signed_out_replayed'      => 'For safety you were signed out everywhere. Sign in again, and change your password if this was not you.',
    'auth.signed_out_not_current'   => 'You were signed out because your sign-in is no longer current: since you signed in, your password was reset, changed or set by an administrator, or the portal\'s database was restored from a backup. Please sign in again. After a restore, an account\'s password, passkeys and Microsoft or Google links are as they were when that backup was taken.',
    'auth.invalid_session_token'    => 'Invalid session token. Please try again.',
    'auth.captcha_failed'           => 'Captcha verification failed.',
    'auth.enter_credentials'        => 'Please enter your username or email and password.',
    'auth.invalid_credentials'      => 'That sign-in name or password is not right.',
    'auth.too_many_attempts'        => 'Too many failed attempts. Please try again in :minutes minutes.',
    'auth.too_many_attempts_one'    => 'Too many failed attempts. Please try again in 1 minute.',
    'auth.must_choose_new_password' => 'Your password was right, but an administrator has asked everybody to choose a new one. Please use "Forgot your password?" below to choose a new password, then sign in. If you sign in with a passkey, Microsoft or Google, nothing has changed for you.',
    'auth.signin_unavailable'       => 'Signing in with a password is temporarily unavailable. Please try again later; if this continues, tell whoever looks after this portal.',
    'auth.new_password'             => 'New Password',
    'auth.confirm_password'         => 'Confirm Password',
    'auth.reset_password'           => 'Reset Password',
    'auth.send_reset_link'          => 'Send Reset Link',
    'auth.email_address'            => 'Email Address',
    'auth.back_to_login'            => 'Back to Sign In',

    // =========================================================================
    // 👤 Account
    // =========================================================================
    'account.title'                 => 'My Account',
    'account.profile'               => 'Profile',
    'account.full_name'             => 'Full Name',
    'account.email'                 => 'Email Address',
    'account.phone'                 => 'Phone Number',
    'account.change_password'       => 'Change Password',
    'account.current_password'      => 'Current Password',
    'account.new_password'          => 'New Password',
    'account.confirm_password'      => 'Confirm New Password',
    'account.update_password'       => 'Update Password',
    'account.linked_accounts'       => 'Linked Accounts',
    'account.passkeys'              => 'PassKeys',
    'account.register_passkey'      => 'Register New PassKey',
    'account.passkey_name'          => 'Passkey Name',
    'account.no_passkeys'           => 'No passkeys registered yet.',
    'account.unlink'                => 'Unlink',
    'account.delete'                => 'Delete',
    'account.link_google'           => 'Link Google Account',
    'account.link_ms365'            => 'Link Microsoft 365 Account',
    'account.account_type'          => 'Account Type',
    'account.member_since'          => 'Member Since',
    'account.last_login'            => 'Last Login',

    // =========================================================================
    // 🏠 Dashboard
    // =========================================================================
    'dashboard.title'               => 'Dashboard',

    // =========================================================================
    // 💰 Expenses
    // =========================================================================
    'expenses.title'                => 'Expenses',
    'expenses.submit_claim'         => 'Submit Claim',
    'expenses.my_claims'            => 'My Claims',
    'expenses.approve'              => 'Approve Claims',
    'expenses.treasury'             => 'Treasury',
    'expenses.new_claim'            => 'New Expense Claim',
    'expenses.claim_title'          => 'Claim Title',
    'expenses.department'           => 'Department',
    'expenses.description'          => 'Description',
    'expenses.amount'               => 'Amount',
    'expenses.date'                 => 'Date',
    'expenses.receipt'              => 'Receipt',
    'expenses.add_line'             => 'Add Line Item',
    'expenses.remove_line'          => 'Remove',
    'expenses.total'                => 'Total',
    'expenses.submit'               => 'Submit Claim',
    'expenses.status_draft'         => 'Draft',
    'expenses.status_submitted'     => 'Submitted',
    'expenses.status_approved'      => 'Approved',
    'expenses.status_rejected'      => 'Rejected',
    'expenses.status_reimbursed'    => 'Reimbursed',
    'expenses.no_claims'            => 'No expense claims found.',
    'expenses.view_claim'           => 'View Claim',
    'expenses.claim_number'         => 'Claim #:number',
    'expenses.submitted_by'         => 'Submitted by',
    'expenses.submitted_on'         => 'Submitted on',
    'expenses.approval_history'     => 'Approval History',
    'expenses.payment_records'      => 'Payment Records',
    'expenses.download_pdf'         => 'Download PDF',
    'expenses.mark_reimbursed'      => 'Mark as Reimbursed',
    'expenses.payment_reference'    => 'Payment Reference',
    'expenses.approve_claim'        => 'Approve',
    'expenses.reject_claim'         => 'Reject',
    'expenses.comments'             => 'Comments',

    // =========================================================================
    // 📅 Calendar / Events
    // =========================================================================
    'calendar.title'                => 'Calendar',
    'calendar.events'               => 'Events',
    'calendar.today'                => 'Today',
    'calendar.month'                => 'Month',
    'calendar.week'                 => 'Week',
    'calendar.day'                  => 'Day',
    'calendar.new_event'            => 'New Event',
    'calendar.edit_event'           => 'Edit Event',
    'calendar.event_title'          => 'Event Title',
    'calendar.start_date'           => 'Start Date',
    'calendar.end_date'             => 'End Date',
    'calendar.start_time'           => 'Start Time',
    'calendar.end_time'             => 'End Time',
    'calendar.location'             => 'Location',
    'calendar.all_day'              => 'All Day',
    'calendar.recurring'            => 'Recurring',
    'calendar.no_events'            => 'No events scheduled.',
    'calendar.preaching_plan'       => 'Preaching Plan',
    'calendar.subscribe'            => 'Subscribe',

    // -------------------------------------------------------------------------
    // Event unavailable (added 20 September 2026) — the ONE page shown for an
    // event that is missing, deleted, a draft, or internal and the viewer may
    // not see it. Deliberately worded not to say WHICH of those applies
    // (see Router::renderEventUnavailable()). 'auth.sign_in' above is reused
    // for the button text rather than duplicated here.
    // -------------------------------------------------------------------------
    'event.unavailable_title'       => 'This event is not available',
    'event.unavailable_signed_out'  => 'It may have been removed, or it may be one that only members can see. If you have an account, sign in and try the link again.',
    'event.unavailable_signed_in'   => 'It may have been removed, or it may be one your account cannot see.',
    'event.unavailable_calendar'    => 'Go to the calendar',

    // =========================================================================
    // 📊 Attendance
    // =========================================================================
    'attendance.title'              => 'Attendance',
    'attendance.record'             => 'Record Attendance',
    'attendance.service_type'       => 'Service Type',
    'attendance.date'               => 'Date',
    'attendance.headcount'          => 'Headcount',
    'attendance.total'              => 'Total',
    'attendance.adults'             => 'Adults',
    'attendance.children'           => 'Children',
    'attendance.visitors'           => 'Visitors',
    'attendance.recent_sessions'    => 'Recent Sessions',
    'attendance.reports'            => 'Reports',
    'attendance.manage_types'       => 'Manage Service Types',
    'attendance.no_sessions'        => 'No attendance sessions recorded.',
    'attendance.save'               => 'Save Attendance',

    // =========================================================================
    // 📦 Asset Tracker
    // =========================================================================
    'assets.title'                  => 'Asset Tracker',
    'assets.subtitle'               => 'Track physical and digital assets — ownership, loans, maintenance, licences, and lost-and-found.',
    'assets.new_asset'              => 'New asset',
    'assets.empty_state'            => 'No assets recorded yet.',
    'assets.export_csv'             => 'Export CSV',

    // =========================================================================
    // 🛡️ Admin
    // =========================================================================
    'admin.title'                   => 'Admin Dashboard',
    'admin.error_log_title'         => 'Error Log',
    'admin.activity_log_title'      => 'Activity Log',
    'admin.user_management_title'   => 'User Management',
    'admin.migrations_title'        => 'Database Migrations',
    'admin.no_errors'               => 'No errors recorded.',
    'admin.no_activity'             => 'No activity recorded.',
    'admin.no_users'                => 'No users found.',
    'admin.add_user'                => 'Add User',
    'admin.edit_user'               => 'Edit User',
    'admin.deactivate_user'         => 'Deactivate',
    'admin.activate_user'           => 'Activate',
    'admin.run_migration'           => 'Run Migration',
    'admin.migration_status'        => 'Status',
    'admin.migration_applied'       => 'Applied',
    'admin.migration_pending'       => 'Pending',

    // =========================================================================
    // ⚙️ Settings
    // =========================================================================
    'settings.title'                => 'Settings',
    'settings.add_setting'          => 'Add Setting',
    'settings.edit_setting'         => 'Edit Setting',
    'settings.save_changes'         => 'Save Changes',
    'settings.setting_deleted'      => 'Setting deleted.',
    'settings.setting_saved'        => 'Setting saved successfully.',
    'settings.root_only_delete'     => 'Only root admins can delete settings.',
    'settings.key'                  => 'Key',
    'settings.value'                => 'Value',
    'settings.updated'              => 'Updated',
    'settings.actions'              => 'Actions',
    'settings.sensitive_hint'       => 'This is a sensitive/encrypted setting. Enter the new plaintext value.',
    'settings.sensitive_badge'      => 'Encrypted in database',
    'settings.search_placeholder'   => 'Search settings by key or value...',
    'settings.settings_count'       => ':count settings|:count settings',
    'settings.use_dot_notation'     => 'Use dot-notation for grouping (e.g. site.name)',
    'settings.sensitive_label'      => 'Sensitive (encrypt in database)',

    // =========================================================================
    // ❓ Help Centre
    // =========================================================================
    'help.title'                    => 'Help Centre',
    'help.subtitle'                 => 'Find guides, tips, and answers for every part of the portal.',
    'help.quick_links'              => 'Quick Links',
    'help.getting_started'          => 'Getting Started',
    'help.getting_started_desc'     => 'Logging in, navigating the portal, first-time setup, and personalising your experience.',
    'help.expenses_title'           => 'Expenses',
    'help.expenses_desc'            => 'Submitting expense claims, uploading receipts, tracking statuses, and understanding the workflow.',
    'help.approvals_title'          => 'Approvals',
    'help.approvals_desc'           => 'For approvers: reviewing claims, making decisions, and leaving comments.',
    'help.treasury_title'           => 'Treasury',
    'help.treasury_desc'            => 'For treasury staff: recording reimbursements, payment references, and generating PDFs.',
    'help.admin_title'              => 'Admin Guide',
    'help.admin_desc'               => 'For administrators: managing settings, user roles, Gatekeeper access, and viewing logs.',
    'help.faq_title'                => 'FAQ',
    'help.faq_desc'                 => 'Frequently asked questions covering login issues, expenses, permissions, and more.',
    'help.submit_expense'           => 'Submit an Expense',
    'help.approve_claim'            => 'Approve a Claim',
    'help.still_need_help'          => 'Still need help?',
    'help.contact_admin'            => 'Contact your system administrator or raise a support request through your organisation\'s IT helpdesk.',

    // =========================================================================
    // 🚫 Error Pages
    // =========================================================================
    'error.page_not_found'          => 'Page Not Found',
    'error.page_not_found_text'     => 'The page you are looking for does not exist or may have been moved.',
    'error.access_denied'           => 'Access Denied',
    'error.access_denied_text'      => 'You do not have permission to access this page. Please contact your administrator if you believe this is an error.',
    'error.access_denied_inline'    => 'Access denied.',
    'error.server_error'            => 'Server Error',
    'error.something_wrong'         => 'Something Went Wrong',
    'error.server_error_text'       => 'An unexpected error occurred. The issue has been logged and our team will look into it. Please try again later.',
    'error.return_to_dashboard'     => 'Return to Dashboard',

    // ───── Inline error messages (flash / form failure paths) — issue #209
    'error.database'                       => 'Database error.',
    'error.db_create_service_type'         => 'Database error creating service type.',
    'error.db_create_session'              => 'Database error creating session.',
    'error.db_update_session'              => 'Database error updating session.',
    'error.db_create_user'                 => 'Database error creating user. Please try again.',
    'error.db_save_template'               => 'Database error saving template.',
    'error.db_save_preferences'            => 'Database error saving preferences.',
    'error.db_update_setting'              => 'Database error updating setting.',
    'error.db_add_setting'                 => 'Database error adding setting.',
    'error.db_create_role'                 => 'Database error creating role.',
    'error.db_import_prepare'              => 'Database error preparing insert.',
    'error.db_export_activity'             => 'Database error exporting activity log.',
    'error.db_with_detail'                 => 'Database error: :detail',
    'error.csrf_failed'                    => 'CSRF check failed.',
    'error.umbrella_admin_only'            => 'Access denied. Only a global administrator can do this.',
    'error.moderator_only'                 => 'Moderator access required.',
    'prayer_requests.error.not_found'      => 'Prayer request not found.',
    'prayer_requests.error.no_access'      => 'You do not have access to this prayer request.',

    // =========================================================================
    // 🔘 Common UI
    // =========================================================================
    'common.submit'                 => 'Submit',
    'common.save'                   => 'Save',
    'common.cancel'                 => 'Cancel',
    'common.delete'                 => 'Delete',
    'common.edit'                   => 'Edit',
    'common.add'                    => 'Add',
    'common.close'                  => 'Close',
    'common.confirm'                => 'Confirm',
    'common.back'                   => 'Back',
    'common.next'                   => 'Next',
    'common.previous'               => 'Previous',
    'common.search'                 => 'Search',
    'common.loading'                => 'Loading...',
    'common.no_results'             => 'No results found.',
    'common.yes'                    => 'Yes',
    'common.no'                     => 'No',
    'common.all_rights_reserved'    => 'All rights reserved.',

    // =========================================================================
    // 📧 Email
    // =========================================================================
    'email.greeting'                => 'Hello :name,',
    'email.regards'                 => 'Kind regards,',
    'email.footer'                  => 'This is an automated message from :site. Please do not reply directly.',

    // =========================================================================
    // 📐 Formatting
    // =========================================================================
    'format.date.short'             => 'd/m/Y',
    'format.date.medium'            => 'j M Y',
    'format.date.long'              => 'l, j F Y',
    'format.datetime.short'         => 'd/m/Y H:i',
    'format.datetime.medium'        => 'j M Y, H:i',
    'format.datetime.long'          => 'l, j F Y \\a\\t H:i',
    'format.decimal_point'          => '.',
    'format.thousands_separator'    => ',',
    'format.currency_position'      => 'before',

    // =========================================================================
    // 🏛️ Venue Bookings (#429)
    // =========================================================================
    // Coverage classification messages — built by Portal\Core\Venues::
    // coverageMessage()/classifyEventCoverage() and surfaced through the
    // calendar's Surface A (event-form inline check) and Surface B
    // (post-save flash). Placeholders: :venue, :date, :window, :room are
    // the only ones classifyEventCoverage() actually populates — :status
    // is deliberately not referenced below since callers never set it.
    // :room (#436) is populated only when a room-scoped check is made;
    // only room_not_covered below actually references it — the other
    // messages are deliberately left un-"room-flavoured" (#436 decision).
    'venues.coverage.venue_missing'      => 'No external venue is linked to this check, so no booking status is available.',
    'venues.coverage.no_booking'         => 'No booking found for :venue on :date — this event may need a venue booking.',
    'venues.coverage.unavailable'        => ':venue is marked unavailable on :date.',
    'venues.coverage.room_not_covered'   => ':venue is booked on :date, but not for :room — this event\'s room has no booking covering it.',
    'venues.coverage.outside_hours'      => 'This event falls outside the booked hours (:window) at :venue on :date.',
    'venues.coverage.unconfirmed'        => 'The booking for :venue on :date has not yet been confirmed.',
    'venues.coverage.closed'             => ':venue is marked closed on :date.',
    'venues.coverage.confirmed'          => ':venue is confirmed and booked for :date (:window).',
    'venues.coverage.multi_day_worst'    => 'Across :count days, the worst case is: :message',

    // Calendar overlay legend (views/_shared_header.php) — the 4-swatch key
    // shown whenever a grid view's venue overlay has bookings to explain.
    'venues.legend.heading'     => 'Venue key:',
    'venues.legend.confirmed'   => 'Confirmed',
    'venues.legend.tentative'   => 'Tentative',
    'venues.legend.closed'      => 'Closed',
    'venues.legend.unavailable' => 'Unavailable',

    // Event-form "is it booked?" venue/room picker (manage/_event_form.php
    // Surface A). #436: venueID/roomID are now PERSISTED on tblEvents (not
    // just a transient advisory check) as well as driving the live check.
    'venues.check.heading'            => 'Venue Booking Check',
    'venues.check.select_label'       => 'External Venue (optional)',
    'venues.check.select_placeholder' => '— Not applicable —',
    'venues.check.help_text'          => 'If this event is being held at a hired external building, pick it here to check its booking status.',
    'venues.check.room_label'         => 'Room (optional)',
    'venues.check.room_placeholder'   => '— Whole venue —',
    'venues.check.room_help'          => 'Pick a specific room to check and record room-level coverage.',

    // App-level labels (venue register admin screens).
    'venues.title'            => 'Venue Bookings',
    'venues.subtitle'         => 'Record and track the hire of external buildings — schedule, agreements, invoices, payments, and calendar conflict warnings.',
    'venues.nav_label'        => 'Venue Bookings',
    'venues.venue_singular'   => 'Venue',
    'venues.venue_plural'     => 'Venues',
    'venues.new_venue'        => 'New Venue',
    'venues.no_venues'        => 'No venues recorded yet.',
    'venues.room_singular'    => 'Room',
    'venues.room_plural'      => 'Rooms',
    'venues.booking_singular' => 'Booking',
    'venues.booking_plural'   => 'Bookings',
    'venues.no_bookings'      => 'No bookings found.',

    // =========================================================================
    // 📍 Location / Geocoordinates / What3Words (#456 Chunk A)
    // =========================================================================
    'location.section'         => 'Location',
    'location.address'         => 'Address',
    'location.address_line1'   => 'Address line 1',
    'location.address_line2'   => 'Address line 2',
    'location.city'            => 'City / town',
    'location.region'          => 'County / region',
    'location.postcode'        => 'Postcode',
    'location.country'         => 'Country',
    'location.latitude'        => 'Latitude',
    'location.longitude'       => 'Longitude',
    'location.what3words'      => 'what3words',
    'location.w3w_placeholder' => '///word.word.word',
    'location.view_on_map'     => 'View on map',
    'location.get_directions'  => 'Get directions',
    'location.open_in_osm'     => 'Open in OpenStreetMap',
    'location.lookup_coords'   => 'Look up coordinates',
    'location.lookup_failed'   => 'Could not look up coordinates — enter them manually or try again later.',
    'location.w3w_invalid'     => 'That does not look like a what3words address (///word.word.word).',
    'location.w3w_unverified'  => 'Saved — but what3words did not recognise that address; double-check the three words.',
    'location.map_attribution' => 'Map data © OpenStreetMap contributors',
    'location.coords_approx'   => 'Approximate location',

    // ── #456 Chunk B — member PII visibility (migration 181) ──────────────
    'location.visibility_coords'    => 'Map location (coordinates)',
    'location.coords_privacy_hint'  => 'A map pin is more precise than your address text. It stays private unless you explicitly share it.',

    // ── #1263 UX review: sign-in pages, footer, display menu, dashboard ──
    'auth.forgot_page_description' => 'Ask for a link to set a new password.',
    'auth.forgot_intro' => 'Enter your email address and we\'ll send you a reset link.',
    'auth.forgot_sent' => 'If an account with that email address exists, a password reset link has been sent. Please check your inbox.',
    'auth.forgot_err_captcha' => 'The robot check did not pass, so no link was requested. Please try again.',
    'auth.forgot_err_expired' => 'That form had been open too long and has expired. Please fill it in again.',
    'auth.reset_page_description' => 'Choose a new password for your account.',
    'auth.reset_no_token' => 'No reset token provided.',
    'auth.reset_expired' => 'This reset link has expired. Please request a new one.',
    'auth.reset_system_error' => 'A system error occurred. Please try again later.',
    'auth.reset_invalid' => 'This reset link is invalid or has already been used.',
    'auth.reset_wait' => 'Too many tries from this connection, so your password has not been changed. Please wait about :minutes minute(s) and try again. A reset link that has not run out will still work then.',
    'auth.reset_enter_new' => 'Enter your new password below.',
    'auth.request_new_link' => 'Request a New Reset Link',
    'auth.confirm_new_password' => 'Confirm New Password',
    'auth.password_requirements' => 'Password requirements:',
    'auth.update_password' => 'Update Password',
    'auth.show_password' => 'Show password',
    'auth.hide_password' => 'Hide password',
    'auth.passkey_requesting' => 'Requesting...',
    'auth.passkey_waiting' => 'Waiting for your passkey...',
    'auth.passkey_verifying' => 'Verifying...',
    'auth.passkey_cancelled' => 'Cancelled.',
    'auth.passkey_failed' => 'Passkey sign-in failed. Please try again.',
    'nav.skip_to_content' => 'Skip to main content',
    'nav.switch_organisation' => 'Switch organisation',
    'display.menu' => 'Display',
    'display.dark_mode' => 'Dark mode',
    'display.colour_blind' => 'Colour-blind colours',
    'display.easy_read' => 'Easy-read text',
    'display.on' => 'On',
    'display.off' => 'Off',
    'display.auto' => 'Auto',
    'dashboard.greeting_morning' => 'Good morning',
    'dashboard.greeting_afternoon' => 'Good afternoon',
    'dashboard.greeting_evening' => 'Good evening',
    'dashboard.greeting_hello' => 'Hello',
    'dashboard.welcome_to' => 'Welcome to :site.',
    'dashboard.step_done' => 'Done:',
    'dashboard.step_todo' => 'To do:',
    'dashboard.your_apps' => 'Your apps',
    'account.heading' => 'My account',
    'notify.by_email' => 'By e-mail',
    'notify.on_device' => 'On this device',
    'footer.links_label' => 'Footer links',
    'footer.help' => 'Help',
    'footer.privacy' => 'Privacy',
    'footer.contact' => 'Contact',

    // 🪧 #1257 B5: every word the noticeboard shows itself. The board's own script looks each one up by this English text
    //    (Portal\Core\NoticeboardWords); a word with no Welsh below stays English.
    'noticeboard.w.add_notice' => '+ Add notice',
    'noticeboard.w.admin' => 'Admin',
    'noticeboard.w.admin_sign_in' => 'Admin sign-in',
    'noticeboard.w.only_admins_can_add_or_manage_notices' => 'Only admins can add or manage notices.',
    'noticeboard.w.incorrect_password' => 'Incorrect password.',
    'noticeboard.w.sign_in' => 'Sign in',
    'noticeboard.w.sign_out' => 'Sign out',
    'noticeboard.w.cancel' => 'Cancel',
    'noticeboard.w.manage' => 'Manage',
    'noticeboard.w.privacy' => 'Privacy',
    'noticeboard.w.contact' => 'Contact',
    'noticeboard.w.close' => 'Close',
    'noticeboard.w.edit' => 'Edit',
    'noticeboard.w.remove' => 'Remove',
    'noticeboard.w.delete' => 'Delete',
    'noticeboard.w.undo' => 'Undo',
    'noticeboard.w.removed' => 'Removed.',
    'noticeboard.w.put_back' => 'Put back.',
    'noticeboard.w.share' => 'Share',
    'noticeboard.w.qr' => 'QR',
    'noticeboard.w.add_to_calendar' => 'Add to calendar',
    'noticeboard.w.download' => 'Download',
    'noticeboard.w.download_pdf' => 'Download PDF',
    'noticeboard.w.open_in_canva' => 'Open in Canva',
    'noticeboard.w.watch_on_x' => 'Watch on {x}',
    'noticeboard.w.discard_this_notice' => 'Discard this notice?',
    'noticeboard.w.discard' => 'Discard',
    'noticeboard.w.keep_editing' => 'Keep editing',
    'noticeboard.w.what_you_have_typed_has_not_been_saved_i' => 'What you have typed has not been saved. If you discard it, it cannot be got back.',
    'noticeboard.w.draft' => 'DRAFT',
    'noticeboard.w.ended' => 'ENDED',
    'noticeboard.w.video' => 'VIDEO',
    'noticeboard.w.today' => 'TODAY',
    'noticeboard.w.this_week' => 'THIS WEEK',
    'noticeboard.w.picture_no_longer_available' => 'PICTURE NO LONGER AVAILABLE',
    'noticeboard.w.picture_no_longer_available2' => 'Picture no longer available',
    'noticeboard.w.today2' => 'Today',
    'noticeboard.w.this_week2' => 'This week',
    'noticeboard.w.all' => 'All',
    'noticeboard.w.search_notices' => 'Search notices',
    'noticeboard.w.no_notices_match_your_search' => 'No notices match your search.',
    'noticeboard.w.no_notices_pinned_yet' => 'No notices pinned yet.',
    'noticeboard.w.no_x_notices_right_now' => 'No {x} notices right now.',
    'noticeboard.w.poster_size' => 'Poster size',
    'noticeboard.w.reduce_motion' => 'Reduce motion',
    'noticeboard.w.scroll_for_more' => 'Scroll for more',
    'noticeboard.w.show_past' => 'Show past (',
    'noticeboard.w.pinned' => ' PINNED',
    'noticeboard.w.on_the_board_n' => 'On the board ({n})',
    'noticeboard.w.n_draft' => '{n} draft',
    'noticeboard.w.n_ended' => '{n} ended',
    'noticeboard.w.title' => 'Title',
    'noticeboard.w.sub_label_kicker' => 'Sub-label / kicker',
    'noticeboard.w.category_filter' => 'Category (filter)',
    'noticeboard.w.colour_text_posters' => 'Colour (text posters)',
    'noticeboard.w.shape' => 'Shape',
    'noticeboard.w.square' => 'Square',
    'noticeboard.w.portrait' => 'Portrait',
    'noticeboard.w.landscape' => 'Landscape',
    'noticeboard.w.tall' => 'Tall',
    'noticeboard.w.extra_tall' => 'Extra tall',
    'noticeboard.w.typeface' => 'Typeface',
    'noticeboard.w.when' => 'When',
    'noticeboard.w.one_off_date' => 'One-off date',
    'noticeboard.w.repeats_weekly' => 'Repeats weekly',
    'noticeboard.w.sundays' => 'Sundays',
    'noticeboard.w.mondays' => 'Mondays',
    'noticeboard.w.tuesdays' => 'Tuesdays',
    'noticeboard.w.wednesdays' => 'Wednesdays',
    'noticeboard.w.thursdays' => 'Thursdays',
    'noticeboard.w.fridays' => 'Fridays',
    'noticeboard.w.saturdays' => 'Saturdays',
    'noticeboard.w.location' => 'Location',
    'noticeboard.w.details' => 'Details',
    'noticeboard.w.event_page_link' => 'Event page link',
    'noticeboard.w.opens_in_a_new_tab' => '(opens in a new tab)',
    'noticeboard.w.event_page_on' => 'Event page on ',
    'noticeboard.w.describe_the_picture' => 'Describe the picture',
    'noticeboard.w.poster_image_video_or_canva' => 'Poster — image, video or Canva',
    'noticeboard.w.upload_image_or_video' => 'Upload image or video',
    'noticeboard.w.preview_how_the_card_will_look' => 'Preview — how the card will look',
    'noticeboard.w.optional' => '— optional',
    'noticeboard.w.overlay_title_date_on_the_poster' => 'Overlay title & date on the poster',
    'noticeboard.w.leave_off_if_your_image_video_canva_alre' => 'Leave off if your image / video / Canva already shows this info (recommended for finished posters).',
    'noticeboard.w.read_out_to_people_who_use_a_screen_read' => 'Read out to people who use a screen reader. If the poster already says everything, describe what it shows.',
    'noticeboard.w.shown_under_the_poster_when_the_notice_i' => 'Shown under the poster when the notice is opened. Plain text: line breaks are kept, nothing else is.',
    'noticeboard.w.uploaded_pictures_are_stored_on_this_por' => 'Uploaded pictures are stored on this portal.',
    'noticeboard.w.you_can_also_drop_a_file_on_the_box_abov' => ' You can also drop a file on the box above, or paste a copied picture.',
    'noticeboard.w.a_draft_is_kept_for_managers_only_until_' => 'A draft is kept for managers only until you pin it.',
    'noticeboard.w.edit_schedule_end_time_all_day_repeats_o' => 'Edit schedule: end time, all day, repeats, or a run of days',
    'noticeboard.w.save_your_changes_here_first' => ' (save your changes here first)',
    'noticeboard.w.attached' => ' attached',
    'noticeboard.w.accepted_x' => 'Accepted: {x}.',
    'noticeboard.w.remove_x_from_the_board_it_also_comes_of' => 'Remove “{x}” from the board? It also comes off the foyer screen and the public website.',
    'noticeboard.w.could_not_save_the_poster_file_may_be_to' => 'Could not save — the poster file may be too large for browser storage. Try a hosted image/video URL instead.',
    'noticeboard.w.preview' => 'Preview',
    'noticeboard.w.edit_notice' => 'Edit notice',
    'noticeboard.w.add_a_notice' => 'Add a notice',
    'noticeboard.w.save_changes' => 'Save changes',
    'noticeboard.w.save_as_draft' => 'Save as draft',
    'noticeboard.w.pin_to_board' => 'Pin to board',
    'noticeboard.w.saving' => 'Saving…',
    'noticeboard.w.uploading_picture' => 'Uploading picture…',
    'noticeboard.w.give_the_notice_a_title_first' => 'Give the notice a title first.',
    'noticeboard.w.wait_for_the_board_to_finish_loading' => 'Wait for the board to finish loading.',
    'noticeboard.w.wait_for_the_notice_to_finish_saving' => 'Wait for the notice to finish saving.',
    'noticeboard.w.wait_for_the_picture_to_finish_uploading' => 'Wait for the picture to finish uploading.',
    'noticeboard.w.saved_as_a_draft_only_managers_can_see_i' => 'Saved as a draft. Only managers can see it.',
    'noticeboard.w.changes_saved' => 'Changes saved',
    'noticeboard.w.pinned_to_the_board' => 'Pinned to the board',
    'noticeboard.w.link_copied_to_clipboard' => 'Link copied to clipboard',
    'noticeboard.w.downloading' => 'Downloading…',
    'noticeboard.w.calendar_event_downloaded' => 'Calendar event downloaded',
    'noticeboard.w.no_date_to_add' => 'No date to add',
    'noticeboard.w.that_file_is_too_big' => 'That file is too big.',
    'noticeboard.w.that_kind_of_file_cannot_be_used' => 'That kind of file cannot be used.',
    'noticeboard.w.could_not_read_that_file_try_a_smaller_f' => 'Could not read that file — try a smaller file or a hosted URL.',
    'noticeboard.w.the_notice_could_not_be_put_back' => 'The notice could not be put back.',
    'noticeboard.w.scan_to_open_this_notice' => 'Scan to open this notice',
    'noticeboard.w.qr_code_linking_to_this_notice' => 'QR code linking to this notice',
    'noticeboard.w.all_notices_posted_by_their_organisers' => '. All notices posted by their organisers.',
    'noticeboard.w.event_name' => 'Event name',
    'noticeboard.w.password' => 'Password',
    'noticeboard.w.venue_address' => 'Venue / address',
    'noticeboard.w.e_g_bring_a_packed_lunch_ages_5_to_11_3_' => 'e.g. Bring a packed lunch. Ages 5 to 11. £3 on the door.',
    'noticeboard.w.e_g_children_in_bright_coats_planting_bu' => 'e.g. Children in bright coats planting bulbs',
    'noticeboard.w.e_g_live_music' => 'e.g. Live Music',
    'noticeboard.w.https_leave_blank_if_the_poster_is_enoug' => 'https://…  (leave blank if the poster is enough)',
    'noticeboard.w.or_paste_an_image_video_url' => '…or paste an image / video URL',
    'noticeboard.w.static_board_thumbnail_image_url_optiona' => 'Static board thumbnail image URL (optional — shown instead of live embed on the board)',
    'noticeboard.w.notices' => 'Notices',
    'noticeboard.w.n_notices' => '{n} notices',
    'noticeboard.w.1_notice' => '1 notice',
    'noticeboard.w.no_notices' => 'No notices',
    'noticeboard.w.colour_x' => 'Colour: {x}',
    'noticeboard.w.teal' => 'Teal',
    'noticeboard.w.rust' => 'Rust',
    'noticeboard.w.mustard' => 'Mustard',
    'noticeboard.w.plum' => 'Plum',
    'noticeboard.w.green' => 'Green',
    'noticeboard.w.navy' => 'Navy',
    'noticeboard.w.cream' => 'Cream',
    'noticeboard.w.coral' => 'Coral',
    'noticeboard.w.notice_details' => 'Notice details',
    'noticeboard.w.notice_board' => 'Notice board',
    'noticeboard.page.nav' => 'Noticeboards',
    'noticeboard.page.suggest' => 'Suggest a notice',
    'noticeboard.page.save_alerts' => 'Save my alert choices',
    'noticeboard.w.tap_poster_event_page_tap_outside_to_clo_b' => 'TAP POSTER → EVENT PAGE   ·   TAP OUTSIDE TO CLOSE',
    'noticeboard.w.tap_outside_to_close_b' => 'TAP OUTSIDE TO CLOSE',
    'noticeboard.w.canva_design_embedded_it_will_render_liv_b' => 'Canva design embedded — it will render live as the poster.',
    'noticeboard.w.video_link_x_attached_the_board_shows_it_b' => 'Video link ({x}) attached — the board shows its picture and a Watch link.',
    'noticeboard.w.video_link_youtube_or_vimeo_b' => 'Video link (YouTube or Vimeo)',
    'noticeboard.w.canva_design_b' => 'Canva design',
    'noticeboard.w.video_b' => 'Video',
    'noticeboard.w.image_b' => 'Image',
    'noticeboard.w.date_c' => 'Date',
    'noticeboard.w.day_of_the_week_c' => 'Day of the week',
    'noticeboard.w.time_c' => 'Time',
    'noticeboard.w.category_c' => 'Category',
    'noticeboard.w.paste_canva_code' => '…or paste a Canva embed code  —  in Canva: Share → More → ‹›Embed → Copy',

    // =========================================================================
    // 🔐 Stay signed in (D-286, D-289). Used by the sign-in page, the account page and the refusal on sensitive pages.
    //    Welsh is added with the pages; a string with no Welsh stays English.
    // =========================================================================
    'auth.stay_signed_in'                 => 'Stay signed in on this browser',
    'auth.stay_signed_in_days'            => 'Stay signed in on this browser for :days days',
    'auth.stay_signed_in_warning'         => 'Only on a device that is yours. Do not tick this on a shared computer.',
    'auth.stay_signed_in_not_allowed'     => 'Your organisation does not allow staying signed in, so this browser will ask again.',
    'auth.stay_signed_in_group_roles'     => 'Your roles come from your Microsoft or Google group and are only read when you sign in, so this browser will ask again.',
    'auth.stay_signed_in_failed'          => 'Staying signed in could not be set up just now, so this browser will ask again. You are signed in as usual.',
    'auth.stay_signed_in_alarm'           => 'For safety you were signed out everywhere. Sign in again, and change your password if this was not you.',
    'auth.stay_signed_in_card_title'      => 'Browsers that stay signed in',
    'auth.stay_signed_in_card_intro'      => 'These browsers were told to keep you signed in. Each visit starts the days again.',
    'auth.stay_signed_in_none'            => 'No browser is set to stay signed in.',
    'auth.stay_signed_in_first_used'      => 'First used',
    'auth.stay_signed_in_last_used'       => 'Last used',
    'auth.stay_signed_in_this_browser'    => 'This browser',
    'auth.stay_signed_in_sign_out_others' => 'Sign out everywhere else',
    'auth.stay_signed_in_signed_out_others' => 'You were signed out of every other browser.',
    'auth.fresh_sign_in_needed'           => 'For this change, please sign out and sign in again.',
    'auth.fresh_sign_in_needed_restored'  => 'You were kept signed in on this browser. For this change, please sign out and sign in again.',

];
