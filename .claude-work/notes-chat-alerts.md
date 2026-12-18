# Notes for the parent: Chat alerts package (for CHANGELOG, FEATURES, DEV_NOTES, CLAUDE.md, .OpenAI/CONTEXT.md)

## CHANGELOG / FEATURES line
Chat alerts (app `chat-alerts`, ships OFF): post short notices into Microsoft Teams, Slack or Google Chat
through each channel's incoming webhook address. Admin, Integrations, Chat alerts: step-by-step guide per tool,
channel list, per-channel notice choices (all off for a new channel), "Send a test message". Migration 380
(`tblChatAlertChannel`).

## CLAUDE.md / CONTEXT.md bullet (suggested wording)
- **Chat alerts.** `Portal\Core\ChatAlerts` is the ONE sender: callers only ask `ChatAlerts::notify('<key>', ['count'=>n | 'kind'=>...], $siteId)`.
  A message is FIXED WORDS + a whole-number count + one of three fixed "kinds" + a portal link; `messageFor()` ignores every
  other context key, so no name, title, amount or prayer words can reach a chat (D-016/#715). A prayer request is announced only
  when live, shared with everyone and NOT anonymous. The webhook address is a secret: `SecretSettings::seal()` in
  `tblChatAlertChannel.webhookSealed`, never shown, logged or flashed; `checkAddress()` accepts only each service's own hosts
  (whole-host or real sub-name compare; Slack path `/services/`, Google Chat `/v1/spaces/`) and is asked again at send time;
  the send is `SafeFetch::post()` only. `notify()` never throws and sends from a shutdown function (after
  `fastcgi_finish_request()` where there is one); at most 6 channels per notice, 5 s timeout, no retry. One fixed word per
  channel records the last result (`RESULT_WORDS`). Hosts are named in `OutsideServices::USED_BY_ORGANISATION['chatAlerts']`
  and `check_outside_hosts_named.py` (`adaptivecards.io` is in NOT_ABOUT_ANYBODY: a schema label in the Teams card).
  Test: `tools/chat-alerts-selftest.php` (113 checks, no database or network).
  Callers: prayer-requests/save + moderate, expenses/submit/save, visitors/public-form, calendar/manage/save (published,
  cancelled/postponed, moved), admin/calendar/moderate (approve), cron/event-reminders (24h window, count 1 per event).

## Not done / could not run
- No MySQL here: nothing database-backed ran (channel rows, admin pages, migration replay, e2e harness, DB self-tests).
- Real Teams/Slack/Google Chat never contacted; payload shapes follow their documented webhook formats (Slack/Google
  `{"text":...}` with `<url|label>` links, Teams Adaptive Card in a `message` envelope). Not verified against live tenants.
- Teams host list also includes `.api.powerplatform.com` (new Power Automate Workflows address shape; the owner listed
  outlook.office.com, *.webhook.office.com, *.logic.azure.com). Owner can drop it by editing `TEAMS_HOSTS` + OutsideServices + the PER_FILE lines.
- Event "moved" detection compares the start text before/after in Manage Events' update only (API updates and bulk edits are not hooked).
  Bulk status changes, the events API, series pages and imports do not call `notify()` yet.
- "Upcoming service reminder" is sent once per event reaching the 24-hour reminder (text: "1 event is coming up soon.").
- Anonymous prayer requests are never announced even if "shared with everyone" (conservative reading of D-016).
- Not added: app-link on Admin > Integrations index; Help page; erasure/data-copy entries (table holds no person data; catalogue decision `not-personal`).
