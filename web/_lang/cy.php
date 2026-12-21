<?php
/**
 * -----------------------------------------------------------------------------
 * Welsh (cy) Translation File 🏴󠁧󠁢󠁷󠁬󠁳󠁿
 * -----------------------------------------------------------------------------
 * Proof-of-concept Welsh translation. Demonstrates the i18n framework with a
 * second language. Missing keys will fall back to the English baseline.
 *
 * @package   Portal\Lang
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.7.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

return [

    // =========================================================================
    // 🧭 Navigation
    // =========================================================================
    'nav.dashboard'         => 'Dangosfwrdd',
    'nav.admin'             => 'Gweinyddu',
    'nav.admin_dashboard'   => 'Dangosfwrdd Gweinyddu',
    'nav.error_log'         => 'Cofnod Gwallau',
    'nav.activity_log'      => 'Cofnod Gweithgaredd',
    'nav.user_management'   => 'Rheoli Defnyddwyr',
    'nav.migrations'        => 'Ymfudiadau',
    'nav.public_website'    => 'Gwefan gyhoeddus',
    'nav.noticeboards'      => 'Hysbysfyrddau',
    'nav.settings'          => 'Gosodiadau',
    'nav.my_account'        => 'Fy Nghyfrif',
    'nav.sign_in'           => 'Mewngofnodi',
    'nav.sign_out'          => 'Allgofnodi',
    'nav.toggle_navigation' => 'Toglo llywio',
    'nav.toggle_dark_mode'  => 'Toglo modd tywyll',
    'nav.change_language'   => 'Newid iaith',

    // 🌐 i18n meta (#210) — Welsh translation provided by the cy.php
    //    translator. If untranslated, the badge text falls back to
    //    English which is acceptable for a meta-message.
    'i18n.partial_coverage_tooltip' => 'Mae\'r iaith hon wedi\'i chyfieithu :percent%. Bydd peth testun yn ymddangos yn Saesneg lle nad oes cyfieithiad.',

    // =========================================================================
    // 🔐 Authentication
    // =========================================================================
    'auth.sign_in'                  => 'Mewngofnodi',
    'auth.sign_in_title'            => 'Mewngofnodi',
    'auth.username_or_email'        => 'Enw Defnyddiwr neu E-bost',
    'auth.password'                 => 'Cyfrinair',
    'auth.forgot_password'          => 'Wedi anghofio\'ch cyfrinair?',
    'auth.must_choose_new_password' => 'Roedd eich cyfrinair yn gywir, ond mae gweinyddwr wedi gofyn i bawb ddewis un newydd. Defnyddiwch "Wedi anghofio\'ch cyfrinair?" isod i ddewis cyfrinair newydd, yna mewngofnodwch. Os byddwch yn mewngofnodi gyda passkey, Microsoft neu Google, nid oes dim wedi newid i chi.',
    'auth.forgot_password_title'    => 'Anghofio Cyfrinair',
    'auth.reset_password_title'     => 'Ailosod Cyfrinair',
    'auth.sign_in_with_ms365'       => 'Mewngofnodi gyda Microsoft 365',
    'auth.sign_in_with_google'      => 'Mewngofnodi gyda Google',
    'auth.sign_in_with_passkey'     => 'Mewngofnodi gyda Passkey',
    'auth.or'                       => 'neu',
    'auth.or_use_passkey'           => 'neu defnyddiwch passkey',
    'auth.terms_notice_heading'     => 'Croeso.',
    'auth.terms_notice'             => 'Mae :site_name ar gyfer ein haelodau a\'r bobl sy\'n helpu i redeg pethau, felly mewngofnodwch gyda\'ch cyfrif eich hun yn unig. I gadw gwybodaeth pawb yn ddiogel, mae\'r porth yn cadw cofnod o fewngofnodi ac o\'r hyn a wneir yma.',
    'auth.password_reset_success'   => 'Mae eich cyfrinair wedi\'i ddiweddaru. Mewngofnodwch os gwelwch yn dda.',
    'auth.invalid_session_token'    => 'Tocyn sesiwn annilys. Ceisiwch eto.',
    'auth.captcha_failed'           => 'Methwyd dilysu captcha.',
    'auth.enter_credentials'        => 'Nodwch eich enw defnyddiwr neu e-bost a chyfrinair.',
    'auth.invalid_credentials'      => 'Manylion annilys.',
    'auth.too_many_attempts'        => 'Gormod o ymgeisiau aflwyddiannus. Ceisiwch eto mewn :minutes munud.',
    'auth.too_many_attempts_one'    => 'Gormod o ymgeisiau aflwyddiannus. Ceisiwch eto mewn 1 munud.',
    'auth.new_password'             => 'Cyfrinair Newydd',
    'auth.confirm_password'         => 'Cadarnhau Cyfrinair',
    'auth.reset_password'           => 'Ailosod Cyfrinair',
    'auth.send_reset_link'          => 'Anfon Dolen Ailosod',
    'auth.email_address'            => 'Cyfeiriad E-bost',
    'auth.back_to_login'            => 'Yn ôl i Fewngofnodi',

    // =========================================================================
    // 🏠 Dashboard
    // =========================================================================
    'dashboard.title'               => 'Dangosfwrdd',

    // =========================================================================
    // 🚫 Error Pages
    // =========================================================================
    'error.page_not_found'          => 'Tudalen Heb ei Chanfod',
    'error.page_not_found_text'     => 'Nid yw\'r dudalen rydych yn chwilio amdani yn bodoli neu efallai ei bod wedi\'i symud.',
    'error.access_denied'           => 'Mynediad Wedi\'i Wrthod',
    'error.access_denied_text'      => 'Nid oes gennych ganiatâd i gael mynediad i\'r dudalen hon. Cysylltwch â\'ch gweinyddwr os credwch fod hyn yn wall.',
    'error.server_error'            => 'Gwall Gweinydd',
    'error.something_wrong'         => 'Aeth Rhywbeth o\'i Le',
    'error.server_error_text'       => 'Digwyddodd gwall annisgwyl. Mae\'r mater wedi\'i gofnodi a bydd ein tîm yn edrych arno. Ceisiwch eto yn nes ymlaen.',
    'error.return_to_dashboard'     => 'Dychwelyd i\'r Dangosfwrdd',

    // =========================================================================
    // 🔘 Common UI
    // =========================================================================
    'common.submit'                 => 'Cyflwyno',
    'common.save'                   => 'Cadw',
    'common.cancel'                 => 'Canslo',
    'common.delete'                 => 'Dileu',
    'common.edit'                   => 'Golygu',
    'common.add'                    => 'Ychwanegu',
    'common.close'                  => 'Cau',
    'common.confirm'                => 'Cadarnhau',
    'common.back'                   => 'Yn ôl',
    'common.next'                   => 'Nesaf',
    'common.previous'               => 'Blaenorol',
    'common.search'                 => 'Chwilio',
    'common.loading'                => 'Yn llwytho...',
    'common.no_results'             => 'Dim canlyniadau.',
    'common.yes'                    => 'Ie',
    'common.no'                     => 'Na',
    'common.all_rights_reserved'    => 'Cedwir pob hawl.',

    // =========================================================================
    // 📐 Formatting
    // =========================================================================
    'format.date.short'             => 'd/m/Y',
    'format.date.medium'            => 'j M Y',
    'format.date.long'              => 'l, j F Y',
    'format.datetime.short'         => 'd/m/Y H:i',
    'format.datetime.medium'        => 'j M Y, H:i',
    'format.datetime.long'          => 'l, j F Y \\a\\m H:i',
    'format.decimal_point'          => '.',
    'format.thousands_separator'    => ',',
    'format.currency_position'      => 'before',

    // =========================================================================
    // 📍 Lleoliad / Cyfesurynnau / What3Words (#456 Chunk A)
    // =========================================================================
    'location.section'         => 'Lleoliad',
    'location.address'         => 'Cyfeiriad',
    'location.address_line1'   => 'Llinell gyfeiriad 1',
    'location.address_line2'   => 'Llinell gyfeiriad 2',
    'location.city'            => 'Dinas / tref',
    'location.region'          => 'Sir / rhanbarth',
    'location.postcode'        => 'Cod post',
    'location.country'         => 'Gwlad',
    'location.latitude'        => 'Lledred',
    'location.longitude'       => 'Hydred',
    'location.what3words'      => 'what3words',
    'location.w3w_placeholder' => '///gair.gair.gair',
    'location.view_on_map'     => 'Gweld ar y map',
    'location.get_directions'  => 'Cael cyfarwyddiadau',
    'location.open_in_osm'     => 'Agor yn OpenStreetMap',
    'location.lookup_coords'   => 'Chwilio cyfesurynnau',
    'location.coords_approx'   => 'Lleoliad bras',

    // ── #456 Chunk B — aelod-benodol PII (mudo 181) ────────────────────────
    'location.visibility_coords'    => 'Lleoliad map (cyfesurynnau)',
    'location.coords_privacy_hint'  => 'Mae pin map yn fwy manwl gywir na thestun eich cyfeiriad. Mae\'n aros yn breifat oni bai eich bod yn ei rannu\'n benodol.',

    // ── #1263 UX review: sign-in pages, footer, display menu, dashboard ──
    'auth.forgot_page_description' => 'Gofynnwch am ddolen i osod cyfrinair newydd.',
    'auth.forgot_intro' => 'Nodwch eich cyfeiriad e-bost ac fe anfonwn ddolen ailosod atoch.',
    'auth.forgot_sent' => 'Os oes cyfrif gyda\'r cyfeiriad e-bost hwnnw, mae dolen ailosod cyfrinair wedi\'i hanfon. Edrychwch yn eich mewnflwch.',
    'auth.forgot_err_captcha' => 'Ni lwyddodd y prawf robot, felly ni ofynnwyd am ddolen. Ceisiwch eto.',
    'auth.forgot_err_expired' => 'Roedd y ffurflen honno ar agor yn rhy hir ac mae wedi dod i ben. Llenwch hi eto.',
    'auth.reset_page_description' => 'Dewiswch gyfrinair newydd ar gyfer eich cyfrif.',
    'auth.reset_no_token' => 'Ni ddarparwyd tocyn ailosod.',
    'auth.reset_expired' => 'Mae\'r ddolen ailosod hon wedi dod i ben. Gofynnwch am un newydd.',
    'auth.reset_system_error' => 'Digwyddodd gwall system. Ceisiwch eto yn nes ymlaen.',
    'auth.reset_invalid' => 'Mae\'r ddolen ailosod hon yn annilys neu mae eisoes wedi\'i defnyddio.',
    'auth.reset_wait' => 'Gormod o ymgeisiau o\'r cysylltiad hwn, felly nid yw eich cyfrinair wedi\'i newid. Arhoswch tua :minutes munud a cheisiwch eto. Bydd dolen ailosod nad yw wedi dod i ben yn dal i weithio bryd hynny.',
    'auth.reset_enter_new' => 'Nodwch eich cyfrinair newydd isod.',
    'auth.request_new_link' => 'Gofyn am Ddolen Ailosod Newydd',
    'auth.confirm_new_password' => 'Cadarnhau\'r Cyfrinair Newydd',
    'auth.password_requirements' => 'Gofynion cyfrinair:',
    'auth.update_password' => 'Diweddaru\'r Cyfrinair',
    'auth.show_password' => 'Dangos y cyfrinair',
    'auth.hide_password' => 'Cuddio\'r cyfrinair',
    'auth.passkey_requesting' => 'Yn gofyn...',
    'auth.passkey_waiting' => 'Yn aros am eich passkey...',
    'auth.passkey_verifying' => 'Yn gwirio...',
    'auth.passkey_cancelled' => 'Wedi canslo.',
    'auth.passkey_failed' => 'Methodd mewngofnodi gyda passkey. Ceisiwch eto.',
    'nav.skip_to_content' => 'Neidio i\'r prif gynnwys',
    'nav.switch_organisation' => 'Newid sefydliad',
    'display.menu' => 'Arddangos',
    'display.dark_mode' => 'Modd tywyll',
    'display.colour_blind' => 'Lliwiau i\'r lliwddall',
    'display.easy_read' => 'Testun hawdd ei ddarllen',
    'display.on' => 'Ymlaen',
    'display.off' => 'I ffwrdd',
    'display.auto' => 'Awtomatig',
    'dashboard.greeting_morning' => 'Bore da',
    'dashboard.greeting_afternoon' => 'Prynhawn da',
    'dashboard.greeting_evening' => 'Noswaith dda',
    'dashboard.greeting_hello' => 'Helo',
    'dashboard.welcome_to' => 'Croeso i :site.',
    'dashboard.step_done' => 'Wedi\'i wneud:',
    'dashboard.step_todo' => 'I\'w wneud:',
    'dashboard.your_apps' => 'Eich apiau',
    'account.heading' => 'Fy nghyfrif',
    'notify.by_email' => 'Trwy e-bost',
    'notify.on_device' => 'Ar y ddyfais hon',
    'footer.links_label' => 'Dolenni\'r troedyn',
    'footer.help' => 'Cymorth',
    'footer.privacy' => 'Preifatrwydd',
    'footer.contact' => 'Cysylltu',

    // Added with the first member-experience pass (#1263). Written without a
    // Welsh speaker to check them: please have a fluent speaker review these.
    'nav.account_menu_of' => 'Dewislen cyfrif ar gyfer :name',
    'nav.notification_preferences' => 'Dewisiadau hysbysiadau',
    'nav.help_centre' => 'Canolfan gymorth',
    'dashboard.welcome_title' => 'Croeso',
    'dashboard.welcome_text' => 'Ychydig o leoedd gwerth edrych arnynt yn eich wythnosau cyntaf:',
    'dashboard.welcome_getting_started' => 'Dechrau arni: canllaw byr',
    'dashboard.welcome_hide' => 'Cuddio hyn',
    'dashboard.no_apps_title' => 'Nid oes unrhyw apiau wedi\'u troi ymlaen i chi eto',
    'dashboard.no_apps_text' => 'Nid yw eich sefydliad wedi troi ymlaen unrhyw apiau y gallwch eu hagor.',
    'dashboard.no_apps_ask' => 'I ofyn am fynediad, ysgrifennwch at',
    'dashboard.no_apps_ask_admin' => 'I ofyn am fynediad, cysylltwch â gweinyddwr eich sefydliad.',
    'error.who_to_ask_403' => 'Os ydych yn credu y dylech gael mynediad, gofynnwch i weinyddwr eich sefydliad.',
    'error.go_back' => 'Yn ôl',
    'error.help_centre' => 'Canolfan gymorth',
    'error.finding_things' => 'Dod o hyd i bethau yn y porth',
    'help.search_label' => 'Chwilio\'r pynciau cymorth',
    'help.search_button' => 'Chwilio',
    'help.search_none' => 'Nid oes unrhyw bynciau cymorth yn cyfateb i\'ch chwiliad.',
    'help.search_clear' => 'Dangos pob pwnc',
    'auth.trouble_signing_in' => 'Trafferth mewngofnodi?',
    'account.on_this_page' => 'Ar y dudalen hon',

];
