<?php
/**
 * tools/settings-schema-selftest.php
 *
 * The kinds of value each setting may hold (#1240), against a database loaded
 * from web/_sql/full_schema.sql:
 *   - every setting the install script seeds has a type, and its own seeded
 *     value passes its own check (otherwise a fresh portal would hold values
 *     its Settings page refuses);
 *   - the settings where a wrong value does harm refuse the wrong value;
 *   - every question on a topic page is a real, ordinary, editable setting:
 *     seeded, not secret, not one nothing reads, not locked to its own page.
 *
 *   SELFTEST_DB_NAME=selftest_settingsschema SELFTEST_DB_PORT=... php tools/settings-schema-selftest.php
 */

declare(strict_types=1);

$dbName = (string) getenv('SELFTEST_DB_NAME');
if (preg_match('/^selftest_/', $dbName) !== 1) {
    fwrite(STDERR, "REFUSED: set SELFTEST_DB_NAME to a database whose name starts with selftest_\n");
    exit(2);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    getenv('SELFTEST_DB_HOST') !== false ? (string) getenv('SELFTEST_DB_HOST') : '127.0.0.1',
    getenv('SELFTEST_DB_USER') !== false ? (string) getenv('SELFTEST_DB_USER') : 'root',
    getenv('SELFTEST_DB_PASS') !== false ? (string) getenv('SELFTEST_DB_PASS') : '',
    $dbName,
    getenv('SELFTEST_DB_PORT') !== false ? (int) getenv('SELFTEST_DB_PORT') : 3306
);

$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core';
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === false) {
        return;
    }
    $file = $core . DIRECTORY_SEPARATOR . substr($class, strlen('Portal\\Core\\')) . '.php';
    if (is_file($file) === true) {
        require $file;
    }
});

use Portal\Core\SettingSchema as S;

$pass = 0;
$fail = 0;
$ok = static function (string $label, bool $passed, string $detail = '') use (&$pass, &$fail): void {
    if ($passed === true) {
        $pass++;
        echo 'PASS — ' . $label . "\n";
        return;
    }
    $fail++;
    echo 'FAIL — ' . $label . ($detail === '' ? '' : "\n        " . mb_substr($detail, 0, 2000)) . "\n";
};

$rows = $db->query('SELECT `settingKey`, `settingValue`, `isSensitive` FROM `tblSettings` WHERE `siteID` IS NULL')->fetch_all(MYSQLI_ASSOC);
$ok('the install script seeded settings to look at', count($rows) > 500, (string) count($rows));
$undeclared = [];
$failing    = [];
$seeded     = [];
foreach ($rows as $row) {
    $key = (string) $row['settingKey'];
    $seeded[strtolower($key)] = (int) $row['isSensitive'];
    if (S::isDeclared($key) === false) {
        $undeclared[] = $key;
    }
    $answer = S::check($key, (string) $row['settingValue']);
    if ($answer['ok'] !== true) {
        $failing[] = $key . ': ' . $answer['problem'];
    }
}
$ok('every seeded setting has a type', $undeclared === [], implode(', ', $undeclared));
$ok('every seeded value passes its own check', $failing === [], implode("\n", $failing));

$refused = [
    ['auth.password.minLength', '5'], ['auth.password.minLength', 'twelve'], ['auth.password.minLength', '200'],
    ['auth.password.maxLength', '500'], ['auth.rateLimit.maxAttempts', '0'], ['auth.rateLimit.windowMinutes', '0'],
    ['portal.trustedProxies', 'everyone'], ['portal.trustedProxies', '0.0.0.0/0'], ['portal.trustedProxyHeader', 'x-real-ip'],
    ['portal.gatekeeper.enabled', '1'], ['portal.maintenance.active', 'true'],
    ['backup.schedule.keep', '0'], ['offboarding.erasureMode', 'now'],
    ['push.endpointHostAllowlist', 'com'], ['push.endpointHostAllowlist', 'fcm.googleapis.com,localhost'],
    ['hymns.remote.baseUrl', 'http://example.org'], ['hymns.remote.baseUrl', 'https://127.0.0.1/'],
    ['assets.gepir_endpoint', 'https://169.254.169.254/'],
    ['calendar.brandColor', 'red'], ['calendar.displayIcon', '"><script>'],
    ['privacy.policyURL', '/privacy'], ['privacy.policyURL', '/Privacy/?x=1'], ['milestones.digest_recipients', 'office@example.org'], ['calendar.defaultView', 'agenda'],
    ['privacy.policyURL', 'javascript:alert(1)'], ['privacy.policyURL', '//evil.example'], ['site.brandLogoURL', 'http://x.example/a.png'],
    ['portal.headers.permissions_policy', "camera=()\r\nSet-Cookie: a=b"], ['portal.headers.x_frame_options', 'ALLOWALL'],
    ['worship.song_verse_separator', '/(unclosed'], ['privacy.erasureContact', 'not an address'],
    ['portal.alerts.recipients', 'a@example.org, nonsense'], ['payments.paypal.mode', 'production'],
    ['payments.test_mode', 'off'], ['expenses.approvalThreshold', 'lots'], ['sms.dailyCap', '-1'],
    ['translation.monthCapPence', '-5'], ['cfstream.uploadMintPerHour', 'unlimited'],
    ['api.events.list.enabled', '1'], ['API.Events.List.Enabled', '1'], ['rota.enabled', 'true'],
    ['site.url', 'ftp://example.org'], ['ai_assist.local.baseUrl', 'file:///etc/passwd'],
];
foreach ($refused as [$key, $value]) {
    $ok('refused: ' . $key . ' = ' . json_encode($value), S::check($key, $value)['ok'] === false);
}

$accepted = [
    ['auth.password.minLength', '14'], ['api.events.list.enabled', 'false'], ['rota.enabled', '0'],
    ['portal.trustedProxies', '203.0.113.7, 2001:db8::/32'], ['ai_assist.local.baseUrl', 'http://localhost:11434'],
    ['translation.libre.baseUrl', 'http://127.0.0.1:5000'], ['privacy.policyURL', '/our-privacy-policy'], ['milestones.digest_recipients', 'treasurer, care_team'], ['calendar.defaultView', 'weekend'],
    ['feeds.maxEventsPerFeed', ''], ['giving.retention.years', ''], ['expenses.approvalThreshold', '750'],
    ['display.dateFormat', 'd/m/Y'], ['some.brand.new.key', 'anything at all'],
];
foreach ($accepted as [$key, $value]) {
    $answer = S::check($key, $value);
    $ok('accepted: ' . $key . ' = ' . json_encode($value), $answer['ok'] === true, $answer['problem']);
}

$stored = static fn (string $k): string => ['auth.password.minLength' => '12', 'payments.test_mode' => '1'][$k] ?? '';
$ok('a longest password shorter than the shortest is refused', S::crossCheck('auth.password.maxLength', '10', $stored, false) !== '');
$ok('switching real payments on needs a confirmation', S::crossCheck('payments.test_mode', '0', $stored, false) !== '');
$ok('and passes with one', S::crossCheck('payments.test_mode', '0', $stored, true) === '');

$lockers = ['MailRoutes', 'PublicWebsite', 'NoticeboardFoyer', 'Currency', 'ExchangeRates', 'Countries', 'Site', 'Maintenance',
    'Capabilities', 'RegistrationRetention', 'ActivityLogRetention', 'NetworkAddressRetention', 'ConsentRetention',
    'MemberLimits', 'GeocodeCacheRetention', 'Transcription', 'TranscriptRetention', 'OutsideServices', 'WebhookPorts'];
$fields   = [];
$problems = [];
foreach (S::topics() as $slug => $topic) {
    foreach ($topic['sections'] as $section) {
        foreach (($section['fields'] ?? []) as $field) {
            $key = (string) $field['key'];
            if (isset($fields[$key]) === true) {
                $problems[] = $key . ' is asked twice';
            }
            $fields[$key] = true;
            if (array_key_exists(strtolower($key), $seeded) === false) {
                $problems[] = $key . ' is not seeded';
            } elseif ($seeded[strtolower($key)] === 1) {
                $problems[] = $key . ' is a secret';
            }
            if (S::isUnused($key) === true) {
                $problems[] = $key . ' is read by nothing';
            }
            foreach ($lockers as $class) {
                if (call_user_func(['Portal\\Core\\' . $class, 'lockedInGeneralEditor'], $key) === true) {
                    $problems[] = $key . ' is locked to its own page by ' . $class;
                }
            }
            if (Portal\Core\GivingRetention::lockedInGeneralEditor($key, true, true) === true) {
                $problems[] = $key . ' is locked to its own page by GivingRetention';
            }
        }
    }
}
$ok('the topic pages ask a useful number of questions', count($fields) >= 60, (string) count($fields));
$ok('every question is a seeded, ordinary, unlocked setting that something reads', $problems === [], implode("\n", $problems));

echo "\nchecks: " . ($pass + $fail) . ', passed ' . $pass . ', failed ' . $fail . "\n";
echo $fail > 0 ? "VERDICT: FAILED\n" : "VERDICT: PASSED\n";
exit($fail > 0 ? 1 : 0);
