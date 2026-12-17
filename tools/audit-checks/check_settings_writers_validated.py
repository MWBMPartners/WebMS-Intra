#!/usr/bin/env python3
"""Every file that writes a setting checks the value, or says why it need not.

The Settings pages ask Portal\\Core\\SettingSchema whether a value is one the
setting can hold before storing it (#1240). This check finds every PHP file
under web/ that inserts into or updates tblSettings and requires it either to
ask SettingSchema, or to be on the list below with the reason.

It fails both ways: a new writer on neither side, and a listed file that no
longer writes settings (or has started asking SettingSchema).

What it cannot see: whether a listed file's own checks are good enough, and a
write built some other way than "INSERT INTO tblSettings" / "UPDATE tblSettings".
"""
import re
import sys
from pathlib import Path

WEB = Path(__file__).resolve().parents[2] / 'web'
WRITE = re.compile(r'(INSERT(\s+IGNORE)?\s+INTO|UPDATE)\s+`?tblSettings', re.I)
ASKS = re.compile(r'SettingSchema::(check|refusalForRow)\s*\(')

OWN_FORM = 'writes a fixed list of keys from its own form, which judges them itself'
OWN_CLASS = 'the one place that decides these settings, with its own rules for them'
NOT_TYPED = 'records a value the portal works out itself; nobody types it'

EXEMPT = {
    '_core/NoticeboardEvents.php': 'its four settings are each checked against a fixed list inside the class before they are written (#1257, PE)',
    '_core/NoticeboardSuggestions.php': 'its two settings are each checked against a fixed list of words inside the class before they are written (#1257, B4)',
    '_core/Denominations.php': 'its two settings (the denomination word and the day of worship) are each checked against a fixed list inside the class before they are written (D-294); never seeded, never typed',
    '_core/NoticeboardAlerts.php': 'its two settings are each checked against a fixed list inside the class before they are written (#1257, B4)',
    '_apps/admin/ai-assist/save.php': OWN_FORM,
    '_apps/admin/apps/index.php': 'only switches apps on and off, in each app\'s own spelling',
    '_apps/admin/captcha/save.php': OWN_FORM,
    '_apps/admin/exchange-rates/save.php': OWN_FORM,
    '_apps/admin/hymns-save.php': OWN_FORM,
    '_apps/admin/integrations/cloudflare-stream/save.php': OWN_FORM,
    '_apps/admin/integrations/files/save.php': OWN_FORM,
    '_apps/admin/integrations/geocoding/save.php': OWN_FORM,
    '_apps/admin/integrations/google-directory/save.php': OWN_FORM,
    '_apps/admin/integrations/monitoring/save.php': OWN_FORM,
    '_apps/admin/integrations/ms365-mail-save.php': OWN_FORM,
    '_apps/admin/integrations/push/save.php': OWN_FORM,
    '_apps/admin/integrations/sso-accounts-save.php': OWN_FORM,
    '_apps/admin/integrations/webhooks/save.php': OWN_FORM,
    '_apps/admin/integrations/what3words/save.php': OWN_FORM,
    '_apps/admin/integrations/zoom/save.php': OWN_FORM,
    '_apps/admin/maintenance/backup.php': OWN_FORM,
    '_apps/admin/maintenance/offsite-backup.php': OWN_FORM,
    '_apps/admin/settings/attendance/save.php': OWN_FORM,
    '_apps/admin/settings/dismiss-first-run.php': 'writes one fixed flag to 1',
    '_apps/admin/settings/organisation/save.php': OWN_FORM,
    '_apps/admin/settings/privacy-contact/save.php': OWN_FORM,
    '_apps/admin/settings/qr/index.php': OWN_FORM,
    '_apps/admin/settings/repeats/save.php': OWN_FORM,
    '_apps/admin/settings/sabbath/index.php': OWN_FORM,
    '_apps/admin/sites/save.php': OWN_FORM,
    '_apps/admin/sms/save.php': OWN_FORM,
    '_apps/admin/transcription/save.php': OWN_FORM,
    '_apps/admin/translation/save.php': OWN_FORM,
    '_apps/payments/save.php': OWN_FORM,
    '_apps/venues/settings.php': OWN_FORM,
    '_core/ActivityLogCleaner.php': NOT_TYPED,
    '_core/ConnectionSwitch.php': 'writes only the fixed text 0 or 1, to names it builds from a checked family and service (D-291)',
    '_core/Capabilities.php': OWN_CLASS,
    '_core/GeocodeCacheRetention.php': OWN_CLASS,
    '_core/Geocoder.php': NOT_TYPED,
    '_core/GivingRetention.php': OWN_CLASS,
    '_core/MailRoutes.php': OWN_CLASS,
    '_core/AutoUpgrade.php': OWN_CLASS,
    '_core/Maintenance.php': OWN_CLASS,
    '_core/NoticeboardFoyer.php': OWN_CLASS,
    '_core/OsKey.php': 'the one place the Ordnance Survey key is written: judged by its own rules (whyRefused) and sealed (D-290)',
    '_core/OutsideServices.php': OWN_CLASS,
    '_core/PublicWebsite.php': OWN_CLASS,
    '_core/PublicWebsiteSetup.php': OWN_CLASS,
    '_core/Recordings.php': NOT_TYPED,
    '_core/RegistrationRetention.php': OWN_CLASS,
    '_core/RetentionPeriod.php': OWN_CLASS,
    '_core/ScheduledJobTokens.php': NOT_TYPED,
    '_core/SecretSettings.php': 'seals secrets that are already stored; never takes a typed value',
    '_core/SettingLimit.php': OWN_CLASS,
    '_core/SsoGroupRoles.php': OWN_CLASS,
    '_core/SsoGroupGate.php': OWN_CLASS,
    '_core/Site.php': OWN_CLASS,
    '_core/TranscriptRetention.php': OWN_CLASS,
    '_core/WebhookPorts.php': OWN_CLASS,
    '_install/index.php': 'the installer, which writes its own first values',
}


def main() -> int:
    writers, asking = set(), set()
    for path in WEB.rglob('*.php'):
        rel = path.relative_to(WEB).as_posix()
        if rel.startswith(('_sql/', '_vendor/', '_libraries/')):
            continue
        text = path.read_text(encoding='utf-8', errors='replace')
        if WRITE.search(text):
            writers.add(rel)
            if ASKS.search(text):
                asking.add(rel)
    problems = []
    for rel in sorted(writers - asking - set(EXEMPT)):
        problems.append(f'{rel} writes tblSettings without asking SettingSchema::check() and is not on the list')
    for rel in sorted(set(EXEMPT) - writers):
        problems.append(f'{rel} is on the list but no longer writes tblSettings: take it off')
    for rel in sorted(set(EXEMPT) & asking):
        problems.append(f'{rel} asks SettingSchema now: take it off the list')
    if len(asking) < 3:
        problems.append('fewer than three writers ask SettingSchema: the two editors and the grouped pages should')
    if problems:
        print('FAIL: settings writers and their value checks')
        for p in problems:
            print('  - ' + p)
        return 1
    print(f'OK: {len(writers)} files write settings; {len(asking)} ask SettingSchema and {len(EXEMPT)} are listed with a reason.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
