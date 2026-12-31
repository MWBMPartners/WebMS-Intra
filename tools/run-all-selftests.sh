#!/usr/bin/env bash
# Path: tools/run-all-selftests.sh
# -----------------------------------------------------------------------------
# Run every self-test in this repository, in one command 🧪 (#695)
# -----------------------------------------------------------------------------
#     tools/run-all-selftests.sh              every test
#     tools/run-all-selftests.sh --list       just name them, run nothing
#     tools/run-all-selftests.sh --only mail  only the ones whose name matches
#     tools/run-all-selftests.sh --keep       leave the database servers running
#
# WHY THIS EXISTS (the owner's decision, 31 October 2026)
# Each package used to run "the checks that touch what I changed". That cannot
# see a test a DIFFERENT package broke, and it has now failed twice:
#
#   - #690: two tests had been red since some point in migrations 224-232. The
#     cause was migration 231, which created the first `tblSettings` row with a
#     non-empty `siteID` — several long-standing expectations had been true only
#     because no such row existed. Found by accident.
#   - #695: the first run of the whole set found THREE more red tests, none of
#     them broken by the work in hand. #569 added a third page that files an
#     erasure request as already confirmed, and #625 put a per-request script
#     nonce on every page, which two page-comparison tests read as a difference.
#
# A red baseline makes every later package's verification meaningless, and the
# longer it stays the harder it is to work out who caused it.
#
# WHY NOT IN THE PRE-PUSH HOOK (offered to the owner and deliberately not
# chosen). `.githooks/pre-push` was about nine seconds then; measured on
# 11 November 2026 it took two minutes (#919). This is about fifteen
# minutes with three database servers. A push gate that slow gets bypassed with
# `git push --no-verify`, which is worse than not having one.
#
# WHAT IT DOES NOT DO, said plainly:
#   - It does NOT run the end-to-end migration harness (`tools/e2e-migrations/`).
#     That has its own runner, its own engines and its own seven phases, and it
#     takes longer than everything here put together. Run it separately when the
#     database changes.
#   - It does NOT run the audit scripts. `.githooks/pre-push` already runs every
#     one of them on every push, so they are covered where it matters. Run
#     them by hand with:
#         for c in tools/audit-checks/check_*.py; do python3 "$c" || echo "RED $c"; done
#     It DOES run each audit script's OWN SELF-TEST (#919), one row each,
#     named `audit:<check>`. Those rows are not written in this file: they are
#     FOUND, every run, by `tools/audit-check-selftests.py --rows`, which reads
#     the checks and lists the ones that take `--self-test` or `--selftest`.
#     A hand-written list is how this file came to miss five tests before
#     (see the list's own note below). `audit:finder` is that finder judging
#     its own finding — red for a flag spelled some third way, or a self-test
#     function nothing can reach. `--only audit:` runs just these, with no
#     database and no Docker (see NEED_DB below).
#   - It runs ONE database version, 8.0.36 by default (SELFTEST_MYSQL_IMAGE
#     changes it). The workflows run the set twice, on 8.0.36 and 8.4.11. This
#     is a local smoke test of the whole set, not a replacement for them.
#   - It proves nothing about MariaDB, real Apache, a browser, or real hosting.
#     Each test's own header says what it cannot prove.
#
# WHAT IT NEEDS, and what it does when something is missing. Two different
# answers, because they have different costs:
#   - docker, php, python3 — a REFUSAL. Nothing runs at all. (Docker only when
#     something selected needs a database: `--only audit:` needs none, #919.)
#   - node, openssl, tar, rclone, qrencode — a WARNING naming the test that
#     suffers, and the run goes on. This is a reduced set, so the warning says
#     what it costs: without node the site-addresses test FAILS, while the
#     go-live and live-chat tests PASS WITHOUT RUNNING the page's script;
#     without node, or without Chrome, Chromium or Edge, the top-bar and
#     csrf-carriers browser tests REFUSE (exit 2, shown red) — never skip;
#     without rclone the off-site test refuses (exit 2, shown red); without
#     qrencode the QR test skips the part that reads its pictures with an
#     independent encoder.
#     (An earlier version of this header claimed it "refuses rather than
#     running a reduced set that looks complete". That was untrue for all five,
#     and an independent check caught it.)
# Containers are named after this script and started with `--rm`, so no volume
# is left behind; it prints the count of unnamed leftover volumes before and
# after so that is on the record.
#
# PHP VERSION: whatever `php` is on this machine. The workflows pin 8.4, and
# 8.5 for the static-calls test alone, so a difference here is a difference
# from what the pull request will run.
#
# @package   Portal\Tools
# @author    MWBM Partners Ltd (t/a MWservices)
# @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
# @license   All Rights Reserved
# @version   1.0.0
# @link      https://github.com/MWBMPartners/WebMS-Intra/issues/695
# -----------------------------------------------------------------------------

set -uo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO" || exit 1

# 🏷️ Everything this script owns is named after it, so nothing of anybody
#    else's can be removed by mistake, and a leftover is obvious.
PREFIX='runall'
MAIN="${PREFIX}-main"
SECOND="${PREFIX}-second"
LOOSE="${PREFIX}-loose"
PORT_MAIN=33306
PORT_SECOND=33307
PORT_LOOSE=33308
DB_PASS='selftest-root'
IMAGE="${SELFTEST_MYSQL_IMAGE:-mysql:8.0.36}"

WORK="$(mktemp -d "${TMPDIR:-/tmp}/run-all-selftests-XXXXXX")"
LOGS="$WORK/logs"
mkdir -p "$LOGS"
SUMMARY="$WORK/summary.txt"
: > "$SUMMARY"

ONLY=''
LIST_ONLY=0
KEEP=0
while [ "$#" -gt 0 ]; do
    case "$1" in
        --list) LIST_ONLY=1 ;;
        --keep) KEEP=1 ;;
        --only) shift; ONLY="${1:-}" ;;
        --only=*) ONLY="${1#--only=}" ;;
        # The whole header block, not an arbitrary slice: an earlier version
        # printed lines 2-30 and stopped just before "WHAT IT DOES NOT DO" and
        # "WHAT IT NEEDS", which are the two parts somebody asking for help is
        # most likely to want.
        # Every comment line of the header, stopping at the first line that is
        # not one. An earlier version printed a fixed line range and stopped
        # just before "WHAT IT DOES NOT DO" and "WHAT IT NEEDS" — the two parts
        # somebody asking for help most wants.
        -h|--help) awk 'NR == 1 { next } /^#/ { sub(/^# ?/, ""); print; next } { exit }' "${BASH_SOURCE[0]}"; exit 0 ;;
        *) echo "I do not know the option '$1'. Try --help." >&2; exit 2 ;;
    esac
    shift
done

# -----------------------------------------------------------------------------
# 📋 The tests, in the order they run
# -----------------------------------------------------------------------------
# One line each: name | script | database (or '-') | extra environment.
#
# The database name and the extra environment are copied from each test's own
# workflow step, which is the only place that knows what a test needs. READ A
# TEST'S HEADER BEFORE CHANGING ITS LINE.
#
# `web:<folder>` in the extra environment is replaced by a scratch folder of
# that name, CREATED FIRST. That matters more than it looks: most of these
# tests REFUSE outright when `SELFTEST_WEB_DIR` does not already exist, and the
# refusal reads exactly like a failure. Twenty-three of them did that on the
# first run of this set.
# ⚠️ NO COMMENTS INSIDE THE LIST BELOW. It is a heredoc read line by line with
#    `IFS='|' read -r name script db extra`, and the only line it skips is an
#    EMPTY one — so a `#` line becomes a test called "#    something" and the
#    run reports it RED with "Could not open input file". Measured, by putting
#    two comment blocks in there and watching `--only scheduled-jobs` report
#    "2 tests ran; 1 not green".
#
#    FIVE TESTS WERE MISSING FROM THIS LIST, found by round 4 of #775 with this
#    file's own one-liner:
#
#      for f in tools/*-selftest.php; do
#        grep -q "$(basename "$f")" tools/run-all-selftests.sh || echo "$f"
#      done
#
#    `scheduled-jobs` is named in four documents and in the #775 hard gate's
#    own docstring as the guard for everything that gate cannot see — including
#    its one security property, that a job records its start only AFTER its
#    token is accepted — and it was run by nothing automatic anywhere.
#    `portal-check` was in `portal-selftests.yml`, which GitHub has never
#    registered (#754), and absent from here, **which is why this runner could
#    not see the two missing-dependency breaks that happened in it**.
#    `clock-change` is #777's and had been relied on for twenty-two review
#    rounds; the two i18n tests are #763's.
#
# ⚠️ AND THE ONE-LINER IN THAT NOTE IS PHP-ONLY, so it could not see the two
#    NON-PHP self-tests that were also missing. Use this instead:
#
#      find tools -type f -name "*selftest*" | while read -r f; do
#        grep -q "$(basename "$f")" tools/run-all-selftests.sh || echo "$f"
#      done
#
#    `tools/csrf-carriers-selftest.mjs` and
#    `tools/document-write-check-selftest.py` are in EXTRA_SHELL now. Being in
#    a workflow is NOT the inclusion rule — `api-spec-check-selftest.py` is in
#    both, and this file claims to run every self-test in the repository.
#
# ⚠️ AND A ROW MUST NOT CARRY A PORT ITS TEST DOES NOT READ. The `portal-check`
#    row was added with `SELFTEST_WEB_PORT=9833`, and that test reads neither
#    that variable nor any port. The pre-flight scrapes `_PORT…=` out of this
#    table, so a stale listener on a port NO test uses would have refused the
#    whole suite.
TESTS=$(cat <<'LIST'
gdpr-coverage|tools/gdpr-coverage-selftest.php|-|
giving-retention|tools/giving-retention-selftest.php|-|
php-runtime|tools/php-runtime-selftest.php|-|
logo-svg|tools/logo-svg-selftest.php|-|
newsletter-url|tools/newsletter-url-selftest.php|-|
markdown|tools/markdown-selftest.php|-|
job-tokens-secret|tools/job-tokens-secret-selftest.php|-|
sso-new-accounts|tools/sso-new-accounts-selftest.php|-|
brand-colour|tools/brand-colour-selftest.php|-|
clock-change|tools/clock-change-selftest.php|-|
i18n-member-language|tools/i18n-member-language-selftest.php|-|
i18n-member-language-http|tools/i18n-member-language-http-selftest.php|selftest_i18nhttp|
notify-prefs|tools/notify-prefs-selftest.php|selftest_notifyprefs|
rota-swaps|tools/rota-swaps-selftest.php|selftest_rotaswaps|
remembered-sign-in|tools/remembered-sign-in-selftest.php|selftest_remembered|
remembered-sign-in-race|tools/remembered-sign-in-race-selftest.php|selftest_remembered|
stay-signed-in|tools/stay-signed-in-selftest.php|selftest_stayin|web:stay-signed-in SELFTEST_WEB_PORT=9905
account-merge|tools/account-merge-selftest.php|selftest_accountmerge|
pdf-write|tools/pdf-write-selftest.php|-|
asset-identifier|tools/asset-identifier-selftest.php|-|
event-recurrence|tools/event-recurrence-selftest.php|-|
series-repattern|tools/series-repattern-selftest.php|-|
teams-meetings|tools/teams-meetings-selftest.php|-|
noticeboard-video|tools/noticeboard-video-selftest.php|-|
image-clean|tools/image-clean-selftest.php|-|
noticeboard-colours|tools/noticeboard-colours-selftest.php|-|
chat-alerts|tools/chat-alerts-selftest.php|-|
admin-help|tools/admin-help-selftest.php|-|
sso-group-roles|tools/sso-group-roles-selftest.php|-|
sso-test-sign-in|tools/sso-test-sign-in-selftest.php|-|
shared-libraries|tools/shared-libraries-selftest.php|-|
sso-group-gate|tools/sso-group-gate-selftest.php|selftest_ssogate|
sso-gate-pages|tools/sso-gate-pages-selftest.php|selftest_ssogatepages|SELFTEST_WEB_PORT=9942
directory-sync|tools/directory-sync-selftest.php|-|
directory-sync-grace|tools/directory-sync-grace-selftest.php|selftest_dirsyncgrace|
google-directory|tools/google-directory-selftest.php|-|
document-links|tools/document-links-selftest.php|-|
qr|tools/qr-selftest.php|-|QRENCODE
db-server|tools/db-server-selftest.php|-|
roles|tools/roles-selftest.php|-|
memberships|tools/memberships-selftest.php|-|
account-guard|tools/account-guard-selftest.php|-|
attendance-access|tools/attendance-access-selftest.php|-|
anon-checkins|tools/anon-checkins-selftest.php|-|
report-builder|tools/report-builder-selftest.php|-|
time-limit|tools/time-limit-selftest.php|-|
webpush|tools/webpush-selftest.php|-|
safefetch|tools/safefetch-selftest.php|-|SAFEFETCH_SELFTEST_PORT=9053 SAFEFETCH_SELFTEST_TLS_PORT=9054
static-calls|tools/static-calls-selftest.php|-|
cdn-sri|tools/cdn-sri-selftest.php|-|
ics-reader|tools/ics-reader-selftest.php|-|
restore-order|tools/restore-order-selftest.php|-|
backup-archive|tools/backup-archive-selftest.php|-|
app-switch|tools/app-switch-selftest.php|selftest_appswitch|
expense-rules|tools/expense-rules-selftest.php|selftest_expenserules|
member-ux|tools/member-ux-selftest.php|selftest_memberux|
admin-lists|tools/admin-lists-selftest.php|selftest_adminlists|
find-things|tools/find-things-selftest.php|selftest_findthings|
rota-feed|tools/rota-feed-selftest.php|selftest_rotafeed|
member-shell|tools/member-shell-selftest.php|selftest_membershell|
form-keep|tools/form-keep-selftest.php|selftest_formkeep|
form-keep-org|tools/form-keep-org-selftest.php|selftest_formkeeporg|
admin-ux-a|tools/admin-ux-a-selftest.php|selftest_adminuxa|
lists-paging|tools/lists-paging-selftest.php|selftest_listspaging|
expense-withdraw|tools/expense-withdraw-selftest.php|selftest_expensewithdraw|
expense-payment-race|tools/expense-payment-race-selftest.php|selftest_expensepayrace|
expense-edit|tools/expense-edit-selftest.php|selftest_expenseedit|
expense-receipts|tools/expense-receipts-selftest.php|selftest_expreceipts|
my-volunteering|tools/my-volunteering-selftest.php|selftest_myvolunteering|
gdpr-eraser|tools/gdpr-eraser-selftest.php|selftest_gdpreraser|web:gdpr-eraser
erasure-review|tools/erasure-review-selftest.php|selftest_erasurereview|
capabilities|tools/capabilities-selftest.php|selftest_capabilities|
held-texts|tools/held-texts-selftest.php|selftest_heldtexts|
setting-limit|tools/setting-limit-selftest.php|selftest_limit|
password-writer|tools/password-writer-selftest.php|selftest_pwwriter|
retention-caps|tools/retention-caps-selftest.php|selftest_retcaps|
rate-limit-privacy|tools/rate-limit-privacy-selftest.php|selftest_ratelimit|
webhook-retention|tools/webhook-retention-selftest.php|selftest_webhookret|
webhook-delivery|tools/webhook-delivery-selftest.php|selftest_webhookdelivery|SELFTEST_WEB_PORT=10930 WEBHOOK_SELFTEST_RECEIVER_PORT=10931
reserved-words-live|tools/reserved-words-live-selftest.php|selftest_reservedwords|
event-visibility|tools/event-visibility-selftest.php|selftest_visibility|
event-venue-suggest|tools/event-venue-suggest-selftest.php||
feed-resolver|tools/feed-resolver-selftest.php|selftest_resolver|
import-notifier|tools/import-notifier-selftest.php|selftest_notifier|
holiday-sources|tools/holiday-sources-selftest.php|selftest_holidays|
feed-admin|tools/feed-admin-selftest.php|selftest_feedadmin|web:feed-admin
calendar-import|tools/calendar-import-selftest.php|selftest_calimport|
event-address|tools/event-address-selftest.php|selftest_eventaddress|
event-date-range|tools/event-date-range-selftest.php|selftest_eventdaterange|
event-suggester-privacy|tools/event-suggester-privacy-selftest.php|selftest_eventsuggester|
page-head|tools/page-head-selftest.php|selftest_pagehead|SELFTEST_WEB_PORT=9674
care-case-person|tools/care-case-person-selftest.php|selftest_carecase|SELFTEST_WEB_PORT=9162
page-rule|tools/page-rule-selftest.php|selftest_pagerule|SELFTEST_WEB_PORT=9163
api-description-access|tools/api-description-access-selftest.php|selftest_apidesc|SELFTEST_WEB_PORT=9131
year-planner|tools/year-planner-selftest.php|selftest_yearplanner|SELFTEST_WEB_PORT=9141
calendar-pages|tools/calendar-pages-selftest.php|selftest_calendarpages|SELFTEST_WEB_PORT=9142
money-pages|tools/money-pages-selftest.php|selftest_moneypages|SELFTEST_WEB_PORT=9188
geo-token|tools/geo-token-selftest.php|selftest_geotoken|SELFTEST_WEB_PORT=9664
privacy-page|tools/privacy-page-selftest.php|selftest_privpage|SELFTEST_WEB_PORT=9165
erasure-notice|tools/erasure-notice-selftest.php|selftest_erasurenotice|SELFTEST_WEB_PORT=9166
noticeboard-save|tools/noticeboard-save-selftest.php|selftest_nbsave|SELFTEST_WEB_PORT=9167
noticeboard-boards|tools/noticeboard-boards-selftest.php|selftest_nbboards|
noticeboard-schedule|tools/noticeboard-schedule-selftest.php||
noticeboard-schedule-pages|tools/noticeboard-schedule-pages-selftest.php|selftest_nbsched|
noticeboard-manage-pages|tools/noticeboard-manage-pages-selftest.php|selftest_nbmanage|
noticeboard-coming-up|tools/noticeboard-coming-up-selftest.php|selftest_nbsoon|
noticeboard-originals|tools/noticeboard-originals-selftest.php|selftest_nboriginals|
noticeboard-p5p7-fixes|tools/noticeboard-p5p7-fixes-selftest.php|selftest_nbfix|
noticeboard-event-send|tools/noticeboard-event-send-selftest.php|selftest_nbevsend|
noticeboard-suggest|tools/noticeboard-suggest-selftest.php|selftest_nbsuggest|
noticeboard-alerts|tools/noticeboard-alerts-selftest.php|selftest_nbalerts|
noticeboard-b4-fixes|tools/noticeboard-b4-fixes-selftest.php|selftest_nbb4fix|
noticeboard-media-access|tools/noticeboard-media-access-selftest.php|selftest_nbmedia|
noticeboard-b4-alerts-fixes|tools/noticeboard-b4-alerts-fixes-selftest.php|selftest_nbb4alerts|
video-metadata|tools/video-metadata-selftest.php||
noticeboard-b6|tools/noticeboard-b6-selftest.php|selftest_b6|
noticeboard-counts|tools/noticeboard-counts-selftest.php|selftest_nbcounts|
noticeboard-words|tools/noticeboard-words-selftest.php||
noticeboard-ics-pdf|tools/noticeboard-ics-pdf-selftest.php|selftest_nbicspdf|
visitors-access|tools/visitors-access-selftest.php|selftest_visitors|SELFTEST_WEB_PORT=9171
service-plans-access|tools/service-plans-access-selftest.php|selftest_serviceplans|SELFTEST_WEB_PORT=9173
rota-manage|tools/rota-manage-selftest.php|selftest_rotamanage|SELFTEST_WEB_PORT=9174
attendance-record|tools/attendance-record-selftest.php|selftest_attendrecord|SELFTEST_WEB_PORT=9175
attendance-short-codes|tools/attendance-short-codes-selftest.php|selftest_attshort|SELFTEST_WEB_PORT=9185
attendance-types-page|tools/attendance-types-page-selftest.php|selftest_atttypes|SELFTEST_WEB_PORT=9190
attendance-classes|tools/attendance-classes-selftest.php|selftest_attclasses|
attendance-classes-recording|tools/attendance-classes-recording-selftest.php|selftest_attclassrec|SELFTEST_WEB_PORT=9197
attendance-record-browser|tools/attendance-record-browser-selftest.php|selftest_attrecbrowser|SELFTEST_WEB_PORT=9198
attendance-list-filter|tools/attendance-list-filter-selftest.php|selftest_attlistfilter|SELFTEST_WEB_PORT=9187
attendance-report-figures|tools/attendance-report-figures-selftest.php|selftest_attreport|
attendance-report-page|tools/attendance-report-selftest.php|selftest_attrpage|SELFTEST_WEB_PORT=9693
attendance-report-pdf|tools/attendance-report-pdf-selftest.php|selftest_attpdf|SELFTEST_WEB_PORT=9151
attendance-report-formats|tools/attendance-report-formats-selftest.php|selftest_attformats|SELFTEST_WEB_PORT=9186
denominations|tools/denominations-selftest.php|selftest_denominations|SELFTEST_WEB_PORT=9201
denominations-offers|tools/denominations-offers-selftest.php|selftest_denoffers|SELFTEST_WEB_PORT=9202
offboarding-return|tools/offboarding-return-selftest.php|selftest_obreturn|SELFTEST_WEB_PORT=9172
event-place-map|tools/event-place-map-selftest.php|selftest_eventplace|
invite-roles|tools/invite-roles-selftest.php|selftest_inviteroles|SELFTEST_WEB_PORT=9164
invite-delivery|tools/invite-delivery-selftest.php|selftest_invitedelivery|SELFTEST_WEB_PORT=9972
flash|tools/flash-selftest.php|selftest_flash|SELFTEST_WEB_PORT=9973
app-offers|tools/app-offers-selftest.php|selftest_appoffers|SELFTEST_WEB_PORT=9974
first-pages|tools/first-pages-selftest.php|selftest_firstpages|SELFTEST_WEB_PORT=9975
dashboard-coming-up|tools/dashboard-coming-up-selftest.php|selftest_dashcomingup|SELFTEST_WEB_PORT=9938
scheduled-jobs-page|tools/scheduled-jobs-page-selftest.php|selftest_scheduledjobspage|SELFTEST_WEB_PORT=9178
directory-choices|tools/directory-choices-selftest.php|selftest_directorychoices|SELFTEST_WEB_PORT=9976
admin-two-step|tools/admin-two-step-selftest.php|selftest_admintwostep|SELFTEST_WEB_PORT=9977
last-admin|tools/last-admin-selftest.php|selftest_lastadmin|SELFTEST_WEB_PORT=9971
organisation-logo|tools/organisation-logo-selftest.php|selftest_orglogo|SELFTEST_WEB_PORT=9978
consent-retention|tools/consent-retention-selftest.php|selftest_consent|
site-modes|tools/site-modes-selftest.php|selftest_sitemodes|web:site-modes SELFTEST_WEB_PORT=9461
channel|tools/channel-selftest.php|selftest_channel|web:channel SELFTEST_WEB_PORT=9590
portal-address|tools/portal-address-selftest.php|selftest_portaladdress|web:portal-address SELFTEST_WEB_PORT=9660
site-addresses|tools/site-addresses-selftest.php|selftest_siteaddresses|web:site-addresses SELFTEST_WEB_PORT=9650
come-back-addresses|tools/come-back-addresses-selftest.php|selftest_comeback|web:come-back SELFTEST_WEB_PORT=11320
page-scripts|tools/page-scripts-selftest.php|selftest_pagescripts|web:page-scripts SELFTEST_WEB_PORT=9651
help-pages|tools/help-pages-selftest.php|selftest_helppages|web:help-pages SELFTEST_WEB_PORT=9663
linked-files|tools/linked-files-selftest.php|selftest_linkedfiles|web:linked-files SELFTEST_WEB_PORT=9681
attendance-walkins|tools/attendance-walkins-selftest.php|selftest_attwalkins|web:attendance-walkins SELFTEST_WEB_PORT=9655
outside-services|tools/outside-services-selftest.php|selftest_outside|SELFTEST_WEB_PORT=9778
small-group-hidden-home|tools/small-group-hidden-home-selftest.php|selftest_hidden|
series-suggestion-host|tools/series-suggestion-host-selftest.php|selftest_seriessuggest|SELFTEST_WEB_PORT=9847
registration-retention|tools/registration-retention-selftest.php|selftest_regret|SELFTEST_WEB_PORT=9816
activity-log-retention|tools/activity-log-retention-selftest.php|selftest_alret|SELFTEST_WEB_PORT=9932
network-address-retention|tools/network-address-retention-selftest.php|selftest_netaddr|
public-website-tick|tools/public-website-tick-selftest.php|selftest_pwtick|SELFTEST_WEB_PORT=9493
public-door|tools/public-door-selftest.php|selftest_pubdoor|SELFTEST_WEB_PORT=9497
htaccess-apache|tools/htaccess-apache-selftest.php|-|HTACCESS_SELFTEST_PORT=9499
settings-locks|tools/settings-locks-selftest.php|selftest_locks|SELFTEST_WEB_PORT=9836
settings-schema|tools/settings-schema-selftest.php|selftest_settingsschema|
settings-topics|tools/settings-topics-selftest.php|selftest_settingstopics|web:settings-topics SELFTEST_WEB_PORT=9947
settings-delegation|tools/settings-delegation-selftest.php|selftest_settingsdelegation|web:settings-delegation SELFTEST_WEB_PORT=9949
settings-pickers|tools/settings-pickers-selftest.php|selftest_settingspickers|
settings-row-rule-sql|tools/settings-row-rule-sql-selftest.php|selftest_rowrule|
position-refusal|tools/position-refusal-selftest.php|selftest_position|SELFTEST_WEB_PORT=9030
currency|tools/currency-selftest.php|selftest_currency|SELFTEST_WEB_PORT=9966
exchange-rates|tools/exchange-rates-selftest.php|selftest_exrates|SELFTEST_WEB_PORT=9993
provider-spend|tools/provider-spend-selftest.php|selftest_provspend|
assets-api-update|tools/assets-api-update-selftest.php|selftest_assetsapi|SELFTEST_WEB_PORT=9101
assets-deleted-writes|tools/assets-deleted-writes-selftest.php|selftest_assetsdel|SELFTEST_WEB_PORT=9147
money-amount|tools/money-amount-selftest.php|selftest_money|SELFTEST_WEB_PORT=9533
uploads-and-media|tools/uploads-and-media-selftest.php|selftest_upmedia|
geocoder|tools/geocoder-selftest.php|selftest_geocoder|SELFTEST_WEB_PORT=9871
holiday-display|tools/holiday-display-selftest.php|selftest_hdisp|SELFTEST_WEB_PORT=9421
public-holidays|tools/public-holidays-selftest.php|selftest_hpub|SELFTEST_WEB_PORT=9441
integrations-os-key|tools/integrations-os-key-selftest.php|selftest_osk|SELFTEST_WEB_PORT=9431
ukgov-services|tools/ukgov-services-selftest.php|selftest_ukgov|SELFTEST_WEB_PORT=9451
govuk-documents|tools/govuk-documents-selftest.php|selftest_govukdoc|SELFTEST_WEB_PORT=9452
nation-button|tools/nation-button-selftest.php|selftest_nationbtn|SELFTEST_WEB_PORT=9453
liturgical-source|tools/liturgical-source-selftest.php|selftest_litsrc|
liturgical-calendar|tools/liturgical-calendar-selftest.php|selftest_lit|SELFTEST_WEB_PORT=9454
church-list|tools/church-list-selftest.php|selftest_chl|SELFTEST_WEB_PORT=9455
content-translation|tools/content-translation-selftest.php|selftest_cttrans|web:content-translation SELFTEST_WEB_PORT=9671
erasure-pages|tools/erasure-pages-selftest.php|selftest_erasurepages|web:erasure-pages SELFTEST_WEB_PORT=9071
activity-description|tools/activity-description-selftest.php|selftest_actdesc|web:activity-description SELFTEST_WEB_PORT=9933
admin-password|tools/admin-password-selftest.php|selftest_adminpwd|web:admin-password SELFTEST_WEB_PORT=9086
sign-out-new-passwords|tools/sign-out-and-new-passwords-selftest.php|selftest_signout|web:sign-out-new-passwords SELFTEST_WEB_PORT=8471
encryption-key|tools/encryption-key-selftest.php|selftest_keyrot|
encryption-key-pages|tools/encryption-key-pages-selftest.php|selftest_keyrotp|web:encryption-key-pages SELFTEST_WEB_PORT=8461
self-service-password|tools/self-service-password-selftest.php|selftest_sspwd|web:self-service-password SELFTEST_WEB_PORT=9088
event-repeat-pages|tools/event-repeat-pages-selftest.php|selftest_evrep|web:event-repeat SELFTEST_WEB_PORT=9077
transcription-pages|tools/transcription-pages-selftest.php|selftest_transcription|web:transcription SELFTEST_WEB_PORT=9081
install-wide-prefill|tools/install-wide-prefill-selftest.php|selftest_installwide|web:install-wide-prefill SELFTEST_WEB_PORT=9943
settings-secrets|tools/settings-secrets-selftest.php|selftest_settingssecrets|web:settings-secrets SELFTEST_WEB_PORT=9640 SELFTEST_MAIL_PORT=9641
sign-in-limits|tools/sign-in-limits-selftest.php|selftest_signinlimits|web:sign-in-limits SELFTEST_WEB_PORT=9520 SELFTEST_MAIL_PORT=9521
time-zones|tools/time-zones-selftest.php|selftest_timezones|web:time-zones SELFTEST_WEB_PORT=9861
db-session-zone|tools/db-session-zone-selftest.php|selftest_dbzone|SELFTEST_WEB_PORT=9979
upgrade-pages|tools/upgrade-pages-selftest.php|selftest_upgradepages|web:upgrade-pages SELFTEST_WEB_PORT=9850 SELFTEST_WEB_PORT_2=9851
two-step|tools/two-step-selftest.php|selftest_twostep|web:two-step SELFTEST_WEB_PORT=9740
live-chat-moderation|tools/live-chat-moderation-selftest.php|selftest_livechat|web:live-chat SELFTEST_WEB_PORT=9760
go-live-button|tools/go-live-button-selftest.php|selftest_golive|web:go-live SELFTEST_WEB_PORT=9762
activity-log|tools/activity-log-selftest.php|selftest_activitylog|web:activity-log SELFTEST_WEB_PORT=9770
error-words|tools/error-words-selftest.php|selftest_errwords|
data-copy|tools/data-copy-selftest.php|selftest_datacopy|
scheduled-jobs|tools/scheduled-jobs-selftest.php|selftest_scheduledjobs|web:scheduled-jobs SELFTEST_WEB_PORT=9893
portal-check|tools/portal-check-selftest.php|selftest_portalcheck|
task-recurrence|tools/task-recurrence-selftest.php|selftest_taskrecur|web:task-recurrence SELFTEST_WEB_PORT=9896
erasure-killed|tools/erasure-killed-selftest.php|selftest_erasurekilled|SELFTEST_WEB_PORT=9898
profile-photo|tools/profile-photo-selftest.php|selftest_profilephoto|SELFTEST_WEB_PORT=9902
announcement-mail|tools/announcement-mail-selftest.php|selftest_announcemail|SELFTEST_WEB_PORT=9904
safeguarding-recorded-by|tools/safeguarding-recorded-by-selftest.php|selftest_recordedby|SELFTEST_WEB_PORT=9906
settings-history|tools/settings-history-selftest.php|selftest_sethist|SELFTEST_WEB_PORT=9908
mail-pages|tools/mail-pages-selftest.php|selftest_mailpages|web:mail-pages SELFTEST_WEB_PORT=9580
mail-queue|tools/mail-queue-selftest.php|selftest_mailqueue|web:mail-queue SELFTEST_WEB_PORT=9585
mail-queue-pages|tools/mail-queue-pages-selftest.php|selftest_mailqueuepages|web:mail-queue-pages SELFTEST_WEB_PORT=9800 SELFTEST_MAIL_PORT=9801
maillib|tools/maillib/tests/run.php|-|
ukgov-library|tools/ukgov/tests/run.php|-|
churchlist-library|tools/churchlist/tests/run.php|-|
offsite-settings|tools/offsite-settings-selftest.php|selftest_offsite|web:offsite-settings
installer|tools/installer-selftest.php|-|web:installer SELFTEST_DB_PORT_2=33307 SELFTEST_WEB_PORT=9750
db-strict-mode|tools/db-strict-mode-selftest.php|-|web:db-strict SELFTEST_DB_PORT=33308 SELFTEST_DB_NAME=selftest_strict
feed-importer|tools/feed-importer-selftest.php|selftest_importer|FEED
backup-restore|tools/backup-restore-selftest.php|BACKUPUSER:class|
backup-page|tools/backup-page-selftest.php|BACKUPUSER:pages|web:backup-page SELFTEST_WEB_PORT=9480
top-bar|tools/top-bar-selftest.php|selftest_topbar|SELFTEST_WEB_PORT=9682
emergency-offline|tools/emergency-offline-selftest.php|-|
whatsapp-public|tools/whatsapp-public-selftest.php|-|
mailercloud|tools/mailercloud-selftest.php|selftest_mailercloud|
chat-alerts-retry|tools/chat-alerts-retry-selftest.php|selftest_chatretry|
access-pages|tools/access-pages-selftest.php|selftest_accesspages|ALONE web:access-pages SELFTEST_WEB_PORT=9068
LIST
)

# 🧩 NOT ROWS ON PURPOSE (23 December 2026): `tools/top-bar-selftest.mjs` and
#    `tools/page-rule-browser-selftest.mjs` are the browser halves of the
#    `top-bar` and `page-rule` rows. Each is STARTED BY its PHP test, which gives
#    it a running portal's address and arguments (the page-rule one takes a base
#    address and a provider), so a row of their own would refuse for want of
#    those. The one-liner above finds them by name because those two PHP tests
#    mention them.

# 🧮 Two tests are not PHP, so they are run on their own lines below rather
#    than squeezed into the table above.
EXTRA_SHELL='deploy-settings|bash tools/deploy/resolve-settings-selftest.sh
api-spec-check|python3 -I tools/api-spec-check-selftest.py
scheduled-jobs-gate|python3 -I tools/scheduled-jobs-gate-selftest.py
document-write-check|python3 -I tools/document-write-check-selftest.py
clock-writes-check|python3 -I tools/wall-clock-writes-selftest.py
csrf-carriers|node tools/csrf-carriers-selftest.mjs
year-planner-print-browser|node tools/year-planner-print-selftest.mjs
first-visit-overlays|node tools/first-visit-overlays-selftest.mjs
geo-lookup-csrf|node tools/geo-lookup-csrf-selftest.mjs
installer-country-script|node tools/installer-country-script-selftest.mjs
public-door-script|node tools/public-door-script-selftest.mjs
brand-colour-browser|node tools/brand-colour-selftest.mjs
noticeboard-babel-browser|node tools/noticeboard-babel-browser-selftest.mjs
a11y-audit|node tools/a11y-audit-selftest.mjs
form-keep-browser|node tools/form-keep-browser-selftest.mjs
attendance-label-browser|node tools/attendance-label-browser-selftest.mjs
chartjs-browser|node tools/chartjs-browser-selftest.mjs
attendance-report-browser|node tools/attendance-report-browser-selftest.mjs
noticeboard-board-browser|node tools/noticeboard-board-browser-selftest.mjs
passkey-address-browser|node tools/passkey-address-browser-selftest.mjs
offline-page-browser|node tools/offline-page-selftest.mjs
asset-version|php tools/asset-version-selftest.php
asset-cache-busting-browser|node tools/asset-cache-busting-selftest.mjs
page-headers-browser|node tools/page-headers-wrap-selftest.mjs
conditional-fields-browser|node tools/conditional-fields-selftest.mjs
data-list-fits-browser|node tools/data-list-fits-selftest.mjs
column-widths-browser|node tools/column-widths-browser-selftest.mjs
package|bash tools/package/package-selftest.sh
pilot-draft|bash tools/package/pilot-draft-selftest.sh
name-release|bash tools/package/name-release-selftest.sh
display-menu-browser|node tools/display-menu-selftest.mjs'

# 🔎 Every audit check's own self-test (#919), FOUND rather than listed: the
#    finder reads `tools/audit-checks/*.py` with Python's parser and prints one
#    `audit:<check>|<command>` row for each that takes `--self-test` or
#    `--selftest`. Before #919 nothing on this machine ran them, and one stayed
#    red on correct code until somebody happened to run it by hand.
#
#    `audit:finder` is NOT generated, on purpose. If the finder breaks, or
#    meets a self-test spelled in a way it does not know, `--rows` may print
#    fewer rows than it should — and a missing row looks exactly like a test
#    that passed. The fixed row runs the finder's own judgement (`--list`),
#    which exits 1 for any such problem, so a broken finding shows RED here.
#    Its stderr is dropped from `--rows` only because `audit:finder` repeats
#    it where the summary can show it.
AUDIT_ROWS="$(python3 -I tools/audit-check-selftests.py --rows 2>/dev/null)"
EXTRA_SHELL="$EXTRA_SHELL
audit:finder|python3 -I tools/audit-check-selftests.py --list
$AUDIT_ROWS"

if [ "$LIST_ONLY" -eq 1 ]; then
    echo "$TESTS" | sed '/^$/d' | cut -d'|' -f1
    echo "$EXTRA_SHELL" | sed '/^$/d' | cut -d'|' -f1
    rm -rf "$WORK"
    exit 0
fi

# 🐳 Does anything selected need a database? Only rows in the PHP table do —
#    even its '-' rows, because `installer` and `db-strict-mode` reach the
#    second and third servers by port. The shell rows below it (the audit
#    self-tests, the Python and node tests, the package test) touch none.
#    So when `--only` picks no PHP-table row, Docker is neither required nor
#    started: `--only audit:` then runs in seconds on a machine with Docker
#    stopped, and starts nothing on 33306-33308 that another run might be
#    using. Before #919 every run started all three servers, whatever it ran.
NEED_DB=0
while IFS='|' read -r name _rest <&3; do
    [ -z "${name:-}" ] && continue
    case "$name" in *"${ONLY}"*) NEED_DB=1; break ;; esac
done 3<<< "$TESTS"

# -----------------------------------------------------------------------------
# 🧰 What this machine has. A missing program is a REFUSAL, never a quietly
#    reduced run (#646's lesson: ask what a test needs, do not discover it).
# -----------------------------------------------------------------------------
missing=''
required='php python3'
[ "$NEED_DB" -eq 1 ] && required="docker $required"
for program in $required; do
    command -v "$program" > /dev/null 2>&1 || missing="$missing $program"
done
if [ -n "$missing" ]; then
    echo "REFUSED: this script needs$missing on the PATH. Nothing was run." >&2
    rm -rf "$WORK"
    exit 2
fi
if ! command -v node > /dev/null 2>&1; then
    echo "WARNING: node is not on this machine. The site addresses' test will FAIL without it," >&2
    echo "         and the live chat and go-live tests will PASS with the page's script NOT run." >&2
    echo "         The top-bar and csrf-carriers browser tests will REFUSE (shown red)." >&2
fi
for program in openssl tar rclone qrencode; do
    command -v "$program" > /dev/null 2>&1 || case "$program" in
        qrencode) echo "WARNING: qrencode is not on this machine, so the QR test cannot check its own" >&2
                  echo "         pictures against an independent encoder. The rest of it still runs." >&2 ;;
        *)        echo "WARNING: $program is not on this machine, so the off-site backup settings test will" >&2
                  echo "         REFUSE (exit 2) and show as red. Everything else is unaffected." >&2 ;;
    esac
done
if [ "$NEED_DB" -eq 1 ] && ! docker info > /dev/null 2>&1; then
    echo "REFUSED: docker is installed but not running. Nothing was run." >&2
    rm -rf "$WORK"
    exit 2
fi
# Every port the table names, not just the database ones: a stale server left on
# an app port is answered by the test as though it were this run's (see the
# PHP_CLI_SERVER_WORKERS note further down).
# Every one of those ports belongs to a PHP-table row or to a database server,
# so a run that selects no such row (NEED_DB=0) has none to check.
TABLE_PORTS="$(printf '%s\n' "$TESTS" | grep -oE '_PORT[_0-9]*=[0-9]+' | grep -oE '[0-9]+$' | sort -u | tr '\n' ' ')9055"
PORTS_TO_CHECK=''
[ "$NEED_DB" -eq 1 ] && PORTS_TO_CHECK="$PORT_MAIN $PORT_SECOND $PORT_LOOSE $TABLE_PORTS"
for port in $PORTS_TO_CHECK; do
    if (command -v lsof > /dev/null 2>&1) && [ -n "$(lsof -nP -iTCP:"$port" -sTCP:LISTEN 2>/dev/null)" ]; then
        echo "REFUSED: something is already listening on port $port. Nothing was run." >&2
        echo "         A database port (33306-33308) usually means containers a previous run left" >&2
        echo "         behind: docker rm -vf ${PREFIX}-main ${PREFIX}-second ${PREFIX}-loose" >&2
        echo "         Any other port usually means an orphaned 'php -S' from a test that was" >&2
        echo "         interrupted: lsof -nP -iTCP:$port -sTCP:LISTEN names it." >&2
        rm -rf "$WORK"
        exit 2
    fi
done

VOLUMES_BEFORE=0
[ "$NEED_DB" -eq 1 ] && VOLUMES_BEFORE="$(docker volume ls -q -f dangling=true 2>/dev/null | wc -l | tr -d ' ')"

# 🧹 Whatever happens from here — finished, failed, or interrupted — the
#    containers go, WITH their data (`-v`: a plain `docker rm` leaves the
#    volume behind, which is how this machine once came to hold 415 of them
#    taking 101 GB while every agent reported clean-up as done).
# shellcheck disable=SC2329  # it IS called: by `trap cleanup EXIT` just below
cleanup() {
    if [ "$KEEP" -eq 1 ]; then
        echo
        if [ "$NEED_DB" -eq 1 ]; then
            echo "--keep: leaving $MAIN, $SECOND and $LOOSE running, and $WORK in place."
            echo "        Remove them with: docker rm -vf $MAIN $SECOND $LOOSE"
        else
            echo "--keep: leaving $WORK in place. No database server was started."
        fi
        return
    fi
    [ "$NEED_DB" -eq 1 ] && docker rm -vf "$MAIN" "$SECOND" "$LOOSE" > /dev/null 2>&1
    if [ "${red:-1}" -eq 0 ]; then
        rm -rf "$WORK"
    else
        echo
        echo "The logs of everything that ran are in $LOGS"
    fi
    # Nothing touched Docker, so there is no volume count to report.
    [ "$NEED_DB" -eq 1 ] || return 0
    local after
    after="$(docker volume ls -q -f dangling=true 2>/dev/null | wc -l | tr -d ' ')"
    echo
    echo "Unnamed leftover volumes: $VOLUMES_BEFORE before, $after after."
    if [ "$after" -gt "$VOLUMES_BEFORE" ]; then
        echo "⚠️  This run ADDED $((after - VOLUMES_BEFORE)). That should not happen — every container"
        echo "    here is started with --rm and removed with -v. Worth looking into."
    fi
}
trap cleanup EXIT
# 🛑 A separate handler for an interrupt: after a trap returns, bash CARRIES ON.
#    With cleanup on INT alone, Ctrl-C took the database servers down and then
#    ran every remaining test against nothing. `exit` here runs the EXIT trap
#    once and stops.
trap 'echo; echo "Interrupted."; exit 130' INT TERM

ask() {
    local container="$1"
    shift
    docker exec -i -e MYSQL_PWD="$DB_PASS" "$container" mysql -uroot -h 127.0.0.1 --protocol=TCP "$@"
}

if [ "$NEED_DB" -eq 1 ]; then
    echo "▶ Starting three database servers ($IMAGE)."
    for spec in "$MAIN $PORT_MAIN" "$SECOND $PORT_SECOND" "$LOOSE $PORT_LOOSE"; do
        # shellcheck disable=SC2086
        set -- $spec
        docker rm -vf "$1" > /dev/null 2>&1
        # Data lives in memory (fast, and nothing is left behind) unless
        # SELFTEST_DB_IN_MEMORY=0: a small machine can run out of room there,
        # and MySQL then stops answering or refuses a table create.
        MEMORY_ARGS="--tmpfs /var/lib/mysql"
        if [ "${SELFTEST_DB_IN_MEMORY:-1}" = "0" ]; then
            MEMORY_ARGS=""
        fi
        # shellcheck disable=SC2086
        if ! docker run -d --rm --name "$1" -e MYSQL_ROOT_PASSWORD="$DB_PASS" -p "$2:3306" \
                $MEMORY_ARGS "$IMAGE" > /dev/null; then
            echo "REFUSED: could not start $1." >&2
            exit 2
        fi
    done
    for container in "$MAIN" "$SECOND" "$LOOSE"; do
        ready=0
        for _ in $(seq 1 120); do
            if ask "$container" -e 'SELECT 1' > /dev/null 2>&1; then ready=1; break; fi
            sleep 1
        done
        if [ "$ready" -eq 0 ]; then
            echo "REFUSED: $container did not accept a query within two minutes." >&2
            docker logs "$container" 2>&1 | tail -20 >&2
            exit 2
        fi
    done
    # 🪢 One server's own setting is deliberately LOOSE, because that is what the
    #    strict-mode test needs: it proves DbServer::connect() makes the connection
    #    strict whatever the server was set to.
    ask "$LOOSE" -e "SET GLOBAL sql_mode = ''" > /dev/null
    ask "$MAIN" -e 'SELECT VERSION() AS server, @@GLOBAL.sql_mode AS sql_mode' 2>/dev/null | sed 's/^/  /'

    # 🪤 EVERY loop over this table reads it on file descriptor 3, NOT on stdin.
    #    Loading the schema uses `docker exec -i`, which reads stdin — and if the
    #    loop is fed by `<<< "$TESTS"` on stdin, the FIRST schema load swallows the
    #    rest of the test list. The first run of this script built exactly one
    #    database and then reported 37 red tests, every one of them "Unknown
    #    database". Nothing about the message points at the cause.
    echo "▶ Building a throwaway database per test."
    built=0
    while IFS='|' read -r name script db extra <&3; do
        [ -z "${name:-}" ] && continue
        case "$name" in *"${ONLY}"*) ;; *) [ -n "$ONLY" ] && continue ;; esac
        case "$db" in
            '-'|'') continue ;;
            BACKUPUSER:*)
                # 🔐 The backup tests connect as a user of their own with a
                #    password, because what they prove includes what a restore may
                #    and may not do as that user.
                who="backup_${db#BACKUPUSER:}"
                database="selftest_backup_${db#BACKUPUSER:}"
                ask "$MAIN" -e "DROP DATABASE IF EXISTS \`$database\`; CREATE DATABASE \`$database\`;
                    CREATE USER IF NOT EXISTS '$who'@'%' IDENTIFIED BY 'selftest-user';
                    GRANT ALL PRIVILEGES ON \`$database\`.* TO '$who'@'%';" > /dev/null || exit 2
                docker exec -i -e MYSQL_PWD='selftest-user' "$MAIN" mysql -u"$who" \
                    -h 127.0.0.1 --protocol=TCP --default-character-set=utf8mb4 "$database" < web/_sql/full_schema.sql > /dev/null || exit 2
                ;;
            *)
                ask "$MAIN" -e "DROP DATABASE IF EXISTS \`$db\`; CREATE DATABASE \`$db\`" > /dev/null || exit 2
                ask "$MAIN" --default-character-set=utf8mb4 "$db" < web/_sql/full_schema.sql > /dev/null || exit 2
                ;;
        esac
        built=$((built + 1))
    done 3<<< "$TESTS"
    echo "  $built database$([ "$built" -eq 1 ] || echo s) built from web/_sql/full_schema.sql."
else
    echo "▶ Nothing selected needs a database, so no server was started (and Docker was not asked)."
fi

# -----------------------------------------------------------------------------
# 🏃 Run them
# -----------------------------------------------------------------------------
export SELFTEST_DB_HOST=127.0.0.1
export SELFTEST_DB_PORT="$PORT_MAIN"
export SELFTEST_DB_USER=root
export SELFTEST_DB_PASS="$DB_PASS"

ran=0
red=0
record() {                               # record <name> <exit code> <seconds> <log>
    local name="$1" code="$2" seconds="$3" log="$4"
    printf '%-34s %-6s %4ds  %s\n' "$name" \
        "$([ "$code" -eq 0 ] && echo 'green' || echo "RED($code)")" \
        "$seconds" "$(tail -2 "$log" | tr '\n' ' ' | cut -c1-90)" >> "$SUMMARY"
    printf '  %-34s %s (%ds)\n' "$name" \
        "$([ "$code" -eq 0 ] && echo '✓' || echo "✗ exit $code")" "$seconds"
    ran=$((ran + 1))
    [ "$code" -eq 0 ] || red=$((red + 1))
}

echo "▶ Running the tests."
while IFS='|' read -r name script db extra <&3; do
    [ -z "${name:-}" ] && continue
    case "$name" in *"${ONLY}"*) ;; *) [ -n "$ONLY" ] && continue ;; esac

    env_pairs=()
    args=()
    feed=0
    case "$db" in
        '-'|'') ;;
        BACKUPUSER:*)
            env_pairs+=("SELFTEST_DB_NAME=selftest_backup_${db#BACKUPUSER:}"
                        "SELFTEST_DB_USER=backup_${db#BACKUPUSER:}"
                        "SELFTEST_DB_PASS=selftest-user") ;;
        *) env_pairs+=("SELFTEST_DB_NAME=$db") ;;
    esac
    for piece in ${extra:-}; do
        case "$piece" in
            # `ALONE` is a note to whoever reads this table, not a switch: every
            # test here runs one at a time anyway. It marks the one test that
            # MUST be alone — access-pages counts through the server-wide
            # `mysql.general_log`, so anything else on the same server makes it
            # fail spuriously (#689). It is last in the table for that reason.
            ALONE) ;;
            FEED) feed=1 ;;
            # 🔳 The workflow adds --with-qrencode when qrencode is on the
            #    machine: that is the part which reads our own pictures back
            #    with an INDEPENDENT encoder, and it is the only thing that
            #    catches a picture that draws and cannot be read.
            QRENCODE) command -v qrencode > /dev/null 2>&1 && args+=('--with-qrencode') ;;
            web:*) folder="$WORK/web/${piece#web:}"; mkdir -p "$folder"
                   env_pairs+=("SELFTEST_WEB_DIR=$folder") ;;
            *) env_pairs+=("$piece") ;;
        esac
    done

    log="$LOGS/$name.log"
    started=$SECONDS
    if [ "$feed" -eq 1 ]; then
        # 📅 The importer's test needs a stand-in web server handing out
        #    calendar files beside it, which it writes itself first.
        feed_dir="$WORK/calendars"
        mkdir -p "$feed_dir"
        env ${env_pairs[@]+"${env_pairs[@]}"} SELFTEST_FEED_DIR="$feed_dir" SELFTEST_FEED_PORT=9055 \
            php "$script" --write-calendars > "$log" 2>&1
        PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:9055 "$feed_dir/server.php" \
            > "$feed_dir.server.log" 2>&1 &
        feed_pid=$!
        for _ in $(seq 1 30); do
            php -r 'exit(@fsockopen("127.0.0.1", 9055) ? 0 : 1);' && break
            sleep 1
        done
        env ${env_pairs[@]+"${env_pairs[@]}"} SELFTEST_FEED_DIR="$feed_dir" SELFTEST_FEED_PORT=9055 \
            php -d memory_limit=512M "$script" > "$log" 2>&1
        code=$?
        kill "$feed_pid" > /dev/null 2>&1
        # 🧟 AND ITS CHILDREN. `PHP_CLI_SERVER_WORKERS=6` makes `php -S` fork
        #    six workers; killing the master leaves them orphaned to PID 1 and
        #    STILL BOUND to the port. The next run then fails to bind (into a
        #    log nothing reads), the readiness probe gets an answer from the
        #    OLD server and says "ready", and the importer test runs against a
        #    previous run's calendar fixtures and reports GREEN. Measured: six
        #    such workers from an earlier run were still serving port 9055
        #    two hours later, and served a later run's requests.
        #
        #    Matched on this run's own scratch path, which no other process can
        #    share, rather than on the port or on "php -S" — either of those
        #    could kill somebody else's server.
        pkill -f "$feed_dir/server.php" > /dev/null 2>&1
        wait "$feed_pid" 2>/dev/null
    else
        env ${env_pairs[@]+"${env_pairs[@]}"} php -d memory_limit=512M "$script" \
            ${args[@]+"${args[@]}"} > "$log" 2>&1
        code=$?
    fi
    record "$name" "$code" "$((SECONDS - started))" "$log"
done 3<<< "$TESTS"

while IFS='|' read -r name command <&3; do
    [ -z "${name:-}" ] && continue
    case "$name" in *"${ONLY}"*) ;; *) [ -n "$ONLY" ] && continue ;; esac
    log="$LOGS/$name.log"
    started=$SECONDS
    # shellcheck disable=SC2086
    $command > "$log" 2>&1
    record "$name" "$?" "$((SECONDS - started))" "$log"
done 3<<< "$EXTRA_SHELL"

# -----------------------------------------------------------------------------
# 🧾 The answer
# -----------------------------------------------------------------------------
if [ "$ran" -eq 0 ]; then
    echo
    echo "REFUSED: nothing matched --only '$ONLY', so NOTHING RAN. A typo here used to print" >&2
    echo "         \"0 tests ran; 0 not green\" and exit 0, which reads exactly like a clean run." >&2
    echo "         'tools/run-all-selftests.sh --list' names them all." >&2
    exit 2
fi

echo
echo "================================ SUMMARY ================================"
cat "$SUMMARY"
echo "========================================================================="
if [ "$red" -gt 0 ]; then
    echo
    echo "NOT GREEN:"
    grep -v ' green ' "$SUMMARY" | sed 's/^/  /'
fi
echo
echo "$ran test$([ "$ran" -eq 1 ] || echo s) ran; $red not green."
if [ "$red" -gt 0 ] || [ "$KEEP" -eq 1 ]; then
    echo "Full output: $LOGS"
fi
[ "$red" -eq 0 ] || exit 1
exit 0
