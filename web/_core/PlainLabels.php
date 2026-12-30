<?php
// Path: _core/PlainLabels.php
/**
 * -----------------------------------------------------------------------------
 * PlainLabels 🏷️
 * -----------------------------------------------------------------------------
 * Turns a stored code word into words a person can read, at the moment it is
 * shown: "on_request" becomes "On request", "bank-transfer" becomes "Bank
 * transfer", "SettingsSave" becomes "Settings save".
 *
 * FOR DISPLAY ONLY. Never use the answer as a form value, in a query or in a
 * comparison. Nothing stored changes. Every answer is plain text; the caller
 * escapes it for HTML.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved
 * @version   See web/_core/version.php
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class PlainLabels
{
    /** Values where tidying the spelling alone would read wrongly. */
    private const VALUES = [
        'anthropic'   => 'Anthropic',
        'openai'      => 'OpenAI',
        'assemblyai'  => 'AssemblyAI',
        'deepl'       => 'DeepL',
        'google'      => 'Google',
        'gocardless'  => 'GoCardless',
        'paypal'      => 'PayPal',
        'stripe'      => 'Stripe',
        'twilio'      => 'Twilio',
        'messagebird' => 'MessageBird',
        'aws'         => 'Amazon Web Services',
        'ms365'       => 'Microsoft 365',
        'microsoft'   => 'Microsoft',
        'smtp'        => 'Mail server (SMTP)',
        'sms'         => 'Text message',
        'bacs'        => 'BACS',
        'libre'       => 'LibreTranslate',
        'mailermatt'  => 'MailerMatt',
        'rclone'      => 'rclone',
    ];

    /** Short words that are initials. */
    private const INITIALS = [
        'ai' => 'AI', 'api' => 'API', 'dbs' => 'DBS', 'id' => 'ID', 'pdf' => 'PDF',
        'qr' => 'QR', 'rsvp' => 'RSVP', 'sms' => 'SMS', 'url' => 'URL', 'csv' => 'CSV',
    ];

    /**
     * A stored lower-case code word ("in_progress", "one-off") as words.
     *
     * Only text that LOOKS like a code word is touched: lower-case letters and
     * digits, joined by underscores or hyphens. Anything with a space or a
     * capital was written by a person, or is already readable, and comes back
     * exactly as it was given.
     */
    public static function value(string $raw): string
    {
        if (preg_match('/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/', $raw) !== 1) {
            return $raw;
        }
        if (isset(self::VALUES[$raw]) === true) {
            return self::VALUES[$raw];
        }
        return self::sentence(preg_split('/[_-]/', $raw) ?: [$raw]);
    }

    /** The name of a kind of activity ("SettingsSave", "AI_Assist") as words. */
    public static function eventType(string $raw): string
    {
        if (preg_match('/^[A-Za-z0-9_.:-]+$/', $raw) !== 1) {
            return $raw;
        }
        $spaced = preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1 $2', $raw) ?? $raw;
        $words  = preg_split('/[\s_.:-]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [$raw];
        return self::sentence($words);
    }

    /** A table name ("tblEventRSVPs") as words ("Event rsvps"), for the change history. */
    public static function table(string $raw): string
    {
        // The history of settings changes (#484).
        if (strcasecmp($raw, 'tblSettings') === 0) {
            return 'Portal settings';
        }
        if (preg_match('/^tbl[A-Za-z0-9_]+$/', $raw) !== 1) {
            return $raw;
        }
        return self::eventType(substr($raw, 3));
    }

    /** @param array<int, string> $words */
    private static function sentence(array $words): string
    {
        $out = [];
        foreach (array_values($words) as $i => $word) {
            $out[] = self::INITIALS[$word] ?? ($i === 0 ? ucfirst($word) : $word);
        }
        return implode(' ', $out);
    }
}
