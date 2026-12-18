<?php
/**
 * web/_core/SettingSchema.php
 *
 * What a setting may hold, and the ONE check of a value typed for it (#1240).
 *
 * The general settings editor, the topic pages and Admin's grouped settings
 * pages all ask check() before they write. Before this existed each of them
 * accepted any text at all, and a wrong value was found later by whichever
 * page read it, if at all: a password length of "twelve", a date format
 * nobody could read, an on/off switch stored as '1' where its reader asks
 * `=== 'true'` and so read it as off.
 *
 * The facts (types, bounds, spellings, topic pages) are data in
 * _core/data/settings-schema.php. This class only reads them.
 *
 * What this does NOT do: decide WHO may change a setting. That is
 * SettingsRowRule and the lockedInGeneralEditor() rules, and a value that
 * passes check() has passed nothing else.
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

namespace Portal\Core;

final class SettingSchema
{
    /** @var array{keys: array<string, array<string, mixed>>, families: list<array{0: string, 1: array<string, mixed>}>, unused: list<string>, topics: array<string, array<string, mixed>>, delegable: array<string, list<string>>}|null */
    private static ?array $data = null;

    /** @var array<string, array<string, mixed>>|null keys lower-cased */
    private static ?array $byLower = null;

    /** @return array{keys: array, families: array, unused: array, topics: array} */
    private static function data(): array
    {
        if (self::$data === null) {
            self::$data = require __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'settings-schema.php';
            self::$byLower = [];
            foreach (self::$data['keys'] as $key => $spec) {
                self::$byLower[strtolower((string) $key)] = $spec;
            }
        }
        return self::$data;
    }

    /**
     * The declared type of a key, or null when nothing declares one.
     * Key names are compared ignoring capitals, because the database compares
     * them that way: "Site.Name" finds the same row as "site.name".
     *
     * @return array<string, mixed>|null
     */
    public static function spec(string $key): ?array
    {
        $data = self::data();
        $lower = strtolower(trim($key));
        if (isset(self::$byLower[$lower]) === true) {
            return self::$byLower[$lower];
        }
        foreach ($data['families'] as [$pattern, $spec]) {
            if (preg_match($pattern, $lower) === 1) {
                return $spec;
            }
        }
        return null;
    }

    public static function isDeclared(string $key): bool
    {
        return self::spec($key) !== null;
    }

    /** True for a setting nothing in the portal reads at present (#1241). */
    public static function isUnused(string $key): bool
    {
        foreach (self::data()['unused'] as $unused) {
            if (strcasecmp($unused, $key) === 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, array<string, mixed>> */
    public static function topics(): array
    {
        return self::data()['topics'];
    }

    /**
     * One page of the Settings area, or null when there is no such page.
     * That is a topic, or "app-<app>": one app's section of the Apps topic on
     * a page of its own, so it can be handed to the person who looks after
     * that app.
     *
     * @return array<string, mixed>|null
     */
    public static function page(string $slug): ?array
    {
        $topics = self::topics();
        if (isset($topics[$slug]) === true) {
            return $topics[$slug];
        }
        if (str_starts_with($slug, 'app-') === false || isset(self::data()['delegable'][$slug]) === false) {
            return null;
        }
        foreach ($topics['apps']['sections'] as $section) {
            if ('app-' . (string) ($section['app'] ?? '') === $slug) {
                return [
                    'title' => (string) $section['title'],
                    'icon' => (string) $topics['apps']['icon'],
                    'intro' => 'Settings for this part of the portal.',
                    'sections' => [$section],
                ];
            }
        }
        return null;
    }

    /**
     * The settings somebody who has been handed this page may change (#1240).
     * Empty for a page that cannot be handed out.
     *
     * @return list<string>
     */
    public static function delegableKeys(string $slug): array
    {
        return self::data()['delegable'][$slug] ?? [];
    }

    /**
     * May an organisation's own answer to this setting be saved from a topic
     * page by somebody who is not a global administrator? True for a setting
     * on any hand-out-able page's list. Compared ignoring capitals, as the
     * database compares key names.
     */
    public static function isDelegableKey(string $key): bool
    {
        foreach (self::data()['delegable'] as $keys) {
            foreach ($keys as $one) {
                if (strcasecmp($one, $key) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The choices a control offers for this key, or null when the key is
     * typed into a box. Each choice is [stored value, words shown].
     *
     * @return list<array{0: string, 1: string}>|null
     */
    public static function choicesFor(string $key): ?array
    {
        $spec = self::spec($key);
        if ($spec === null) {
            return null;
        }
        if ($spec['t'] === 'bool') {
            return [[(string) $spec['spell'][0], 'Yes'], [(string) $spec['spell'][1], 'No']];
        }
        if ($spec['t'] === 'enum') {
            $choices = ($spec['empty'] ?? false) === true ? [['', 'Not chosen']] : [];
            foreach ($spec['values'] as $value => $label) {
                $choices[] = [(string) $value, (string) $label];
            }
            return $choices;
        }
        return null;
    }

    /**
     * Is this value acceptable for this key?
     *
     * `value` is what should be stored (trimmed for everything but free text
     * that keeps its spacing). `problem` is a sentence for the person, naming
     * what would be accepted instead; it never repeats the value, because the
     * value may be private.
     *
     * A key nothing declares is free text: there is nothing to check it
     * against, and refusing it would stop a global administrator adding a
     * setting for a new feature.
     *
     * `$orgRow` says the value is for one organisation's own row. Emptiness
     * there is handled by the caller (the topic pages delete the row instead
     * of storing ''), so it changes nothing here today.
     *
     * @return array{ok: bool, value: string, problem: string}
     */
    public static function check(string $key, string $value, bool $orgRow = false): array
    {
        $spec = self::spec($key);
        if ($spec === null) {
            return self::ok($value);
        }
        $type  = (string) $spec['t'];
        $text  = trim($value);
        $empty = ($text === '');

        switch ($type) {
            case 'secret':
            case 'custom':
                return self::ok($value);

            case 'textarea':
                return mb_strlen($value) > (int) ($spec['max'] ?? 5000)
                    ? self::no($value, 'That is too long. The most this setting holds is ' . number_format((int) ($spec['max'] ?? 5000)) . ' characters.')
                    : self::ok($value);

            case 'text':
                if (preg_match('/[\r\n\x00]/', $text) === 1) {
                    return self::no($value, 'This setting is one line of text. Take out the line break.');
                }
                return mb_strlen($text) > (int) ($spec['max'] ?? 500)
                    ? self::no($value, 'That is too long. The most this setting holds is ' . number_format((int) ($spec['max'] ?? 500)) . ' characters.')
                    : self::ok($value);

            case 'header_line':
                // A line break here would let a setting add headers of its own
                // to every page the portal sends.
                if (preg_match('/[\x00-\x1F\x7F]/', $text) === 1 || strlen($text) > 2000) {
                    return self::no($value, 'This must be one line of ordinary text, with no line breaks.');
                }
                return self::ok($text);

            case 'bool':
                /** @var array{0: string, 1: string} $spell */
                $spell = $spec['spell'];
                if ($text === $spell[0] || $text === $spell[1]) {
                    return self::ok($text);
                }
                return self::no($value, 'Choose Yes or No. This setting is stored as "' . $spell[0] . '" for yes and "' . $spell[1] . '" for no.');

            case 'enum':
                /** @var array<string, string> $values */
                $values = $spec['values'];
                if ($empty === true && ($spec['empty'] ?? false) === true) {
                    return self::ok('');
                }
                if (array_key_exists($text, $values) === true) {
                    return self::ok($text);
                }
                return self::no($value, 'Choose one of: ' . implode(', ', array_values($values)) . '.');

            case 'int':
                if ($empty === true && ($spec['empty'] ?? false) === true) {
                    return self::ok('');
                }
                $min = (int) $spec['min'];
                $max = (int) $spec['max'];
                if (preg_match('/^-?\d{1,10}$/', $text) !== 1 || (int) $text < $min || (int) $text > $max) {
                    $unit = (string) ($spec['unit'] ?? '');
                    return self::no($value, 'Type a whole number from ' . number_format($min) . ' to ' . number_format($max) . ($unit === '' ? '' : ' (' . $unit . ')') . '.');
                }
                return self::ok((string) (int) $text);

            case 'decimal':
                if ($empty === true && ($spec['empty'] ?? false) === true) {
                    return self::ok('');
                }
                if (preg_match('/^-?\d{1,4}(\.\d{1,10})?$/', $text) !== 1 || (float) $text < (float) $spec['min'] || (float) $text > (float) $spec['max']) {
                    return self::no($value, 'Type a number from ' . $spec['min'] . ' to ' . $spec['max'] . ', for example 0.5.');
                }
                return self::ok($text);

            case 'decimal_money':
                if ($empty === true) {
                    return self::ok('');
                }
                $read = Currency::parseAmount($text, 'GBP');
                if (is_int($read) === false) {
                    return self::no($value, 'Type an amount of money in figures, for example 500 or 500.00.');
                }
                return self::ok($text);

            case 'email':
                if ($empty === true || filter_var($text, FILTER_VALIDATE_EMAIL) !== false) {
                    return self::ok($text);
                }
                return self::no($value, 'That does not look like an e-mail address. It should look like office@example.org');

            case 'email_list':
                if ($empty === true) {
                    return self::ok('');
                }
                foreach (preg_split('/[,;\s]+/', $text) ?: [] as $one) {
                    if ($one !== '' && filter_var($one, FILTER_VALIDATE_EMAIL) === false) {
                        return self::no($value, 'One of those does not look like an e-mail address. Put a comma between each, for example office@example.org, minister@example.org');
                    }
                }
                return self::ok($text);

            case 'role_list':
                // Short names of roles, not people: the reader matches each
                // one against `tblRoles`.`roleKey`. An e-mail address here
                // would match nobody and the message would never be sent.
                if ($empty === true) {
                    return self::ok('');
                }
                foreach (explode(',', $text) as $one) {
                    $one = trim($one);
                    if ($one !== '' && preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $one) !== 1) {
                        return self::no($value, 'Type the short names of roles, with a comma between each, for example treasurer, care_team. An e-mail address does not work here.');
                    }
                }
                return self::ok($text);

            case 'url_https':
                if ($empty === true) {
                    return self::ok('');
                }
                if (stripos($text, 'https://') !== 0 || SafeFetch::check($text)['ok'] !== true) {
                    return self::no($value, 'This must be a web address on the internet that starts with https://');
                }
                return self::ok($text);

            case 'url_local_ok':
                // Deliberately allows a program on the same server
                // (http://localhost:11434 for a local AI model).
                if ($empty === true) {
                    return self::ok('');
                }
                $parts = parse_url($text);
                if (is_array($parts) === false || in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) === false
                    || (string) ($parts['host'] ?? '') === '' || isset($parts['user']) === true || isset($parts['pass']) === true
                    || preg_match('/\s/', $text) === 1) {
                    return self::no($value, 'This must be a web address starting with http:// or https://');
                }
                return self::ok($text);

            case 'url_or_path':
                if ($empty === true) {
                    return self::ok('');
                }
                // /privacy is the page that FORWARDS to this setting, so
                // pointing it there would send visitors round for ever.
                if (strcasecmp($key, 'privacy.policyURL') === 0 && preg_match('#^/+(?:[^/?\#]+/)?privacy/*(?:[?\#].*)?$#i', $text) === 1) {
                    return self::no($value, 'That is the portal\'s own privacy page, which would then send people to itself. Leave this empty to use the portal\'s own page.');
                }
                if (preg_match('#^/(?![/\\\\])[^\s\\\\]*$#', $text) === 1) {
                    return self::ok($text);
                }
                if (preg_match('#^https://[^\s/@]+(/[^\s]*)?$#i', $text) === 1) {
                    return self::ok($text);
                }
                return self::no($value, 'Give a web address starting with https://, or a page on this portal starting with a single /');

            case 'portal_url':
                $judged = PortalAddress::check($text);
                return $judged['problem'] === '' ? self::ok($value) : self::no($value, $judged['problem']);

            case 'hostname':
                if ($empty === true || self::isHostname($text) === true || strcasecmp($text, 'localhost') === 0) {
                    return self::ok($text);
                }
                return self::no($value, 'This must be a name such as example.org, with no https:// and no spaces.');

            case 'hostname_list':
                if ($empty === true) {
                    return self::ok('');
                }
                $items = array_values(array_filter(array_map('trim', explode(',', $text)), static fn (string $h): bool => $h !== ''));
                $most  = (int) ($spec['maxItems'] ?? 50);
                if (count($items) > $most) {
                    return self::no($value, 'That is too many: this setting holds at most ' . $most . ' names.');
                }
                foreach ($items as $host) {
                    if (self::isHostname($host) === false) {
                        return self::no($value, 'Each entry must be a full name such as push.example.com, separated by commas. A bare ending such as "com" is not allowed.');
                    }
                }
                return self::ok($text);

            case 'cidr_list':
                if ($empty === true) {
                    return self::ok('');
                }
                foreach (preg_split('/[,\s]+/', $text) ?: [] as $one) {
                    if ($one === '') {
                        continue;
                    }
                    $bits = explode('/', $one, 2);
                    $isV4 = filter_var($bits[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
                    $isV6 = filter_var($bits[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
                    if (($isV4 === false && $isV6 === false)
                        || (isset($bits[1]) === true && (preg_match('/^\d{1,3}$/', $bits[1]) !== 1 || (int) $bits[1] < 1 || (int) $bits[1] > ($isV4 === true ? 32 : 128)))) {
                        return self::no($value, 'Each entry must be a network address such as 203.0.113.7 or 203.0.113.0/24, separated by commas. An address that means "everybody" (/0) is not allowed.');
                    }
                }
                return self::ok($text);

            case 'hex_colour':
                if ($empty === true || (preg_match('/^#[0-9a-fA-F]{6}$/', $text) === 1 && BrandColour::parse($text) !== null)) {
                    return self::ok($text);
                }
                return self::no($value, 'Choose a colour. It is stored as # and six characters, for example #0d6efd');

            case 'icon_class':
                if ($empty === true || preg_match('/^fa-(solid|regular|brands) fa-[a-z0-9-]+$/', $text) === 1) {
                    return self::ok($text);
                }
                return self::no($value, 'This is the name of a Font Awesome icon, for example fa-solid fa-calendar-days');

            case 'timezone':
                if ($empty === true || Site::isZoneName($text) === true) {
                    return self::ok($text);
                }
                return self::no($value, 'Choose a time zone from the list, for example Europe/London');

            case 'locale':
                if ($empty === true || I18n::isSupported($text) === true) {
                    return self::ok($text);
                }
                return self::no($value, 'Choose a language from the list.');

            case 'role':
                if ($empty === true || preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $text) === 1) {
                    return self::ok($text);
                }
                return self::no($value, 'This is the short name of a role, for example user');

            case 'regex':
                if ($empty === true) {
                    return self::ok('');
                }
                if (strlen($text) > 100 || @preg_match($text, '') === false) {
                    return self::no($value, 'This is a pattern the portal uses to split songs into verses, and it could not be read. Leave it as it was unless you know regular expressions.');
                }
                return self::ok($text);
        }

        return self::ok($value);
    }

    /**
     * The reason a new value for a stored row is refused, or '' when it may
     * be stored. A value identical to the one stored is never refused: it
     * changes nothing.
     */
    public static function refusalForRow(\mysqli $db, int $settingId, string $key, string $value): string
    {
        $stmt = $db->prepare('SELECT `settingValue`, `siteID` FROM `tblSettings` WHERE `settingID` = ?');
        $stmt->bind_param('i', $settingId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (is_array($row) === true && trim((string) $row['settingValue']) === trim($value)) {
            return '';
        }
        $typed = self::check($key, $value);
        if ($typed['ok'] !== true) {
            return $typed['problem'];
        }
        // 🔎 A setting that names roles, people or a venue must name real ones.
        $pointsAt = SettingPickers::whyRefused($db, $key, $typed['value'], (is_array($row) === true && $row['siteID'] === null) ? null : Site::id());
        if ($pointsAt !== '') {
            return $pointsAt;
        }
        return self::crossCheck($key, $typed['value'], static fn (string $k): string => (string) (App::settings($k) ?? ''), false);
    }

    /**
     * Rules that need more than the one value: the other stored values, or
     * a second confirmation. Returns '' when there is no objection.
     *
     * @param callable(string): string $stored reads another setting's value
     */
    public static function crossCheck(string $key, string $value, callable $stored, bool $confirmed): string
    {
        $spec = self::spec($key);
        $rule = (string) ($spec['rule'] ?? '');
        if ($rule === 'password_max') {
            $min = (int) $stored('auth.password.minLength');
            if ($min > 0 && (int) $value < $min) {
                return 'The longest a password may be cannot be shorter than the shortest it may be (' . $min . ').';
            }
        }
        if ($rule === 'password_min') {
            $max = (int) $stored('auth.password.maxLength');
            if ($max > 0 && (int) $value > $max) {
                return 'The shortest a password may be cannot be longer than the longest it may be (' . $max . ').';
            }
        }
        if ($rule === 'going_live' && $value === '0' && $stored($key) !== '0' && $confirmed === false) {
            return 'Switching test payments off means real money is taken from people\'s cards. Do this on the Payments page.';
        }
        return '';
    }

    private static function isHostname(string $name): bool
    {
        return preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{1,62}$/i', $name) === 1;
    }

    /** @return array{ok: bool, value: string, problem: string} */
    private static function ok(string $value): array
    {
        return ['ok' => true, 'value' => $value, 'problem' => ''];
    }

    /** @return array{ok: bool, value: string, problem: string} */
    private static function no(string $value, string $problem): array
    {
        return ['ok' => false, 'value' => $value, 'problem' => $problem];
    }
}
