<?php
// Path: _core/UkGovServices.php
/**
 * -----------------------------------------------------------------------------
 * UK government services: the ONE place that decides 🇬🇧 (D-291, D-292; plan U2)
 * -----------------------------------------------------------------------------
 * The library in `_core/ukgov/` knows how to ASK each service and read its
 * answer. This class decides whether an organisation MAY ask, and with which key.
 * Nothing else may decide either, and nothing else may open the Ordnance Survey
 * key: that is `OsKey::keyFor()`, called from here and nowhere else.
 *
 * THE SERVICES: bank holidays, GOV.UK search, GOV.UK pages, Ordnance Survey
 * Names and Ordnance Survey Places (the five the catalogue marks built). None of
 * them is sent a member's details; the two Ordnance Survey ones are sent the
 * organisation's postcode, and only when an administrator presses a button.
 *
 * THE RULE (see ConnectionSwitch): `ukgov.<service>.withheld` is the
 * installation's and beats `ukgov.<service>.enabled`, which is the
 * organisation's own row alone. Everything is OFF until an organisation switches
 * it on, and an installation can switch it off for everybody.
 *
 * WHOSE KEY.
 *   - Ordnance Survey Names (free): the organisation's own key, else the
 *     installation's (D-290).
 *   - Ordnance Survey Places (PAID, about 3p a look-up): the organisation's OWN
 *     key only, unless the installation has said `ukgov.osPlaces.shareWithOrganisations` (off
 *     by default), because using the installation's key spends somebody else's
 *     money. An own key that cannot be opened is a problem to report and is
 *     NEVER quietly replaced by the installation's key.
 *   - OS Places is asked only by a button, and at most 20 times a day for each
 *     organisation (the owner, 22 December 2026). The count is taken before the
 *     request and a failed request still counts, because Ordnance Survey may
 *     still charge. It is a count, not a priced spend, so `ProviderSpend` is
 *     not touched. The count is taken under a lock, so it is exact even when two
 *     presses arrive in the same moment (check round 2, F4).
 *
 * WHAT IS NEVER KEPT OR SHOWN: the key, the postcode asked about, the words
 * searched for, an address, or a full answer. The pages show a sentence from the
 * library's fixed words, and the activity log gets the service name and one
 * outcome word.
 *
 * WHAT THIS CANNOT DO: tell a real service's answer from a stand-in's. No
 * installation has made a live call, no Ordnance Survey success answer has been
 * seen (there is no key) and no GOV.UK "gone" page has been seen. Real GOV.UK
 * answers were saved on 25 December 2026 (#1272). Because the Ordnance Survey
 * side is still unproved, the page says plainly when a real call fails.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/291-uk-government-services-connection-area.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ukgov' . DIRECTORY_SEPARATOR . 'autoload.php';
// Its own helpers, named here so a script that loads classes by hand (the holidays tests) has them too.
foreach (['ConnectionSwitch.php', 'UkGovFetcher.php', 'OsKey.php', 'SecretSettings.php', 'RateLimiter.php'] as $helper) {
    require_once __DIR__ . DIRECTORY_SEPARATOR . $helper;
}

use MWBM\Connections\Outcome;
use MWBM\UkServices\BankHolidays;
use MWBM\UkServices\Catalogue;
use MWBM\UkServices\GovUkContent;
use MWBM\UkServices\GovUkSearch;
use MWBM\UkServices\Nation;
use MWBM\UkServices\OsNames;
use MWBM\UkServices\OsPlaces;
use MWBM\UkServices\Postcode;

final class UkGovServices
{
    /** The first word of every setting this class owns. */
    public const FAMILY = 'ukgov';

    /** What the general settings editor says when it refuses one of these. */
    public const LOCKED_MESSAGE = 'UK government services are set at Admin, Integrations, UK government services. Nothing was changed.';

    /** The installation-only setting that lets organisations use the installation's key for OS Places. */
    public const SHARE_KEY_SETTING = 'ukgov.osPlaces.shareWithOrganisations';

    /** The most OS Places look-ups one organisation may make in a day. */
    public const OS_PLACES_PER_DAY = 20;

    /**
     * How many times "Check for changes" on a stored GOV.UK page may ask GOV.UK for one organisation in a
     * rolling day. GOV.UK is free and needs no key, so this is about not hammering a public service from a
     * held-down button, not about money; counted exactly as the Places limit is (see takeDailyLook()).
     */
    public const GOVUK_RECHECKS_PER_DAY = 200;

    /** The states a page shows for one service (words come from `stateWords()`). */
    public const STATE_NOT_BUILT = 'not-built';
    public const STATE_WITHHELD  = 'withheld';
    public const STATE_OFF       = 'off';
    public const STATE_ON        = 'on';
    public const STATE_NO_KEY    = 'on-no-key';
    public const STATE_UNREADABLE = 'unreadable';

    // 🔒 =========================================================================
    // The general settings editor
    // =========================================================================

    /**
     * Is this setting one of ours, which the general editor must refuse? Every
     * `ukgov.` name, the Ordnance Survey key included (that one is stored only
     * through `OsKey`, sealed). Capitals are ignored, as everywhere.
     */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strncasecmp($key, 'ukgov.', 6) === 0;
    }

    // 📖 =========================================================================
    // Who may use what
    // =========================================================================

    /** @return list<string> The services that can be switched on at all. */
    public static function services(): array
    {
        return Catalogue::built();
    }

    /** Is this a service we may build a setting from (built, and a plain name)? */
    public static function isSwitchable(string $service): bool
    {
        return ConnectionSwitch::isSafeName($service) === true && Catalogue::isBuilt($service) === true;
    }

    /**
     * Why this organisation may not ask this service now: null when it may, or a
     * `ConnectionSwitch::WHY_` word. A service not built is always refused.
     */
    public static function whyNotAllowed(\mysqli $db, int $siteId, string $service): ?string
    {
        return ConnectionSwitch::whyNotAllowed($db, $siteId, self::FAMILY, $service, Catalogue::isBuilt($service));
    }

    /**
     * Does the installation let organisations use ITS key for the paid OS Places?
     * Null when that cannot be read (treated as no).
     */
    public static function sharesKey(\mysqli $db): ?bool
    {
        return ConnectionSwitch::installationFlag($db, self::SHARE_KEY_SETTING);
    }

    /**
     * Which key an Ordnance Survey service would use for this organisation, said in
     * words and never as the key.
     *
     * @return string one of OsKey::WHOSE_* ('own', 'installation', 'none', 'own-unreadable'); for
     *                OS Places an installation key that may not be shared reads 'none'
     */
    public static function keyOwnerFor(\mysqli $db, int $siteId, string $service): string
    {
        $whose = OsKey::status($db, $siteId)['whose'];
        if ($service === 'osPlaces' && $whose === OsKey::WHOSE_INSTALLATION && self::sharesKey($db) !== true) {
            return OsKey::WHOSE_NONE;
        }

        return $whose;
    }

    /**
     * The key to send, or null. The ONLY caller of `OsKey::keyFor()`. Never print or log it.
     */
    private static function keyFor(\mysqli $db, int $siteId, string $service): ?string
    {
        $whose = self::keyOwnerFor($db, $siteId, $service);
        if ($whose !== OsKey::WHOSE_OWN && $whose !== OsKey::WHOSE_INSTALLATION) {
            return null;
        }

        return OsKey::keyFor($db, $siteId);
    }

    /**
     * What a page says about one service for this organisation: one of the STATE_
     * words. Services that need a key and have none read "on, but there is no key".
     */
    public static function state(\mysqli $db, int $siteId, string $service): string
    {
        if (Catalogue::isBuilt($service) !== true) {
            return self::STATE_NOT_BUILT;
        }
        $why = self::whyNotAllowed($db, $siteId, $service);
        if ($why === ConnectionSwitch::WHY_WITHHELD) {
            return self::STATE_WITHHELD;
        }
        if ($why === ConnectionSwitch::WHY_UNREADABLE) {
            return self::STATE_UNREADABLE;
        }
        if ($why !== null) {
            return self::STATE_OFF;
        }
        if (Catalogue::usesOsKey($service) === true && self::keyFor($db, $siteId, $service) === null) {
            return self::STATE_NO_KEY;
        }

        return self::STATE_ON;
    }

    /** The plain words for a STATE_ word. */
    public static function stateWords(string $state): string
    {
        return match ($state) {
            self::STATE_ON         => 'On',
            self::STATE_NO_KEY     => 'On, but there is no key to use',
            self::STATE_WITHHELD   => 'Withheld by whoever runs this installation',
            self::STATE_UNREADABLE => 'Cannot be read, so treated as off',
            self::STATE_NOT_BUILT  => 'Not available',
            default                => 'Off',
        };
    }

    /**
     * Switch a service on or off for ONE organisation (never installation-wide).
     *
     * @return string 'saved', 'withheld', 'unreadable', 'not-built' or 'failed'
     */
    public static function setEnabled(\mysqli $db, int $siteId, string $service, bool $on): string
    {
        if (self::isSwitchable($service) !== true) {
            return 'not-built';
        }

        return ConnectionSwitch::setEnabled($db, $siteId, self::FAMILY, $service, $on);
    }

    /** Withhold or release a service for the whole installation (the page asks for a global administrator). */
    public static function setWithheld(\mysqli $db, string $service, bool $withheld): bool
    {
        return self::isSwitchable($service) === true && ConnectionSwitch::setWithheld($db, self::FAMILY, $service, $withheld);
    }

    /** Let organisations use the installation's key for OS Places, or stop that. */
    public static function setSharesKey(\mysqli $db, bool $on): bool
    {
        return ConnectionSwitch::setInstallationFlag($db, self::SHARE_KEY_SETTING, $on);
    }

    // 🌐 =========================================================================
    // Asking
    // =========================================================================

    /** The fetcher the library is handed. */
    public static function fetcher(\mysqli $db): UkGovFetcher
    {
        return new UkGovFetcher(self::isSelfTestDatabase($db));
    }

    /**
     * The published list of bank holidays, or null when this organisation may not
     * use the service (ask `whyNotAllowed()`).
     */
    public static function bankHolidays(\mysqli $db, int $siteId): ?Outcome
    {
        if (self::whyNotAllowed($db, $siteId, 'bankHolidays') !== null) {
            return null;
        }

        return (new BankHolidays(self::fetcher($db)))->fetch();
    }

    /**
     * Why the holidays feature may not ask GOV.UK for the bank-holiday list, in
     * plain words for a page, or null when it may (D-291, check round 1, F1).
     * The holidays feature fetches that list itself, so it asks THIS, and the
     * switch on the UK government services page really governs it.
     */
    public static function bankHolidaysRefusal(\mysqli $db, int $siteId): ?string
    {
        $why = self::whyNotAllowed($db, $siteId, 'bankHolidays');
        if ($why === null) {
            return null;
        }
        $kept = ' The holidays already listed stay as they are.';
        if ($why === ConnectionSwitch::WHY_WITHHELD) {
            return 'The Bank Holidays service is withheld by whoever runs this installation, so the UK list was not asked.' . $kept;
        }
        if ($why === ConnectionSwitch::WHY_OFF) {
            return 'The Bank Holidays service is switched off, so the UK list was not asked. Switch it on at Admin, Integrations, UK government services.' . $kept;
        }

        return 'The settings for the Bank Holidays service could not be read, so the UK list was not asked.' . $kept;
    }

    /** Search GOV.UK for the words typed, or null when not allowed. */
    public static function govUkSearch(\mysqli $db, int $siteId, string $words, int $howMany = 10): ?Outcome
    {
        if (self::whyNotAllowed($db, $siteId, 'govUkSearch') !== null) {
            return null;
        }

        return (new GovUkSearch(self::fetcher($db)))->find($words, $howMany);
    }

    /** What GOV.UK says about one page path, or null when not allowed. */
    public static function govUkContent(\mysqli $db, int $siteId, string $path): ?Outcome
    {
        if (self::whyNotAllowed($db, $siteId, 'govUkContent') !== null) {
            return null;
        }

        return (new GovUkContent(self::fetcher($db)))->about($path);
    }

    /**
     * Which nation is a postcode in? OS Names first (free); OS Places only when it
     * is on, has the organisation's own key (or a shared one) and is within today's
     * limit, and Names was not used or answered but found nothing (a Names failure is
     * reported as it is, never answered by the paid service). A BT postcode is
     * Northern Ireland from its letters and nobody is asked. Null when neither service may be used.
     * Only the postcode leaves the portal, and only a full UK postcode.
     *
     * @return Outcome|null on success `['nation' => <a Nation word>]` (or with a count from Places)
     */
    public static function nationForPostcode(\mysqli $db, int $siteId, string $postcode): ?Outcome
    {
        if (Postcode::normalise($postcode) === null) {
            return Outcome::failed(Outcome::NOT_VALID);
        }
        // 🇬🇧 A BT postcode is Northern Ireland from its letters alone. Ordnance Survey Names covers
        //    Great Britain only, so asking it (or the paid Places service) would send a postcode out
        //    for nothing and could cost money (check round 2, F1). Nobody is asked.
        if (Postcode::area($postcode) === 'BT') {
            return Outcome::success(['nation' => Nation::NORTHERN_IRELAND, 'fromLetters' => true]);
        }
        // The free service first. `$namesAnswered` is true only when it really gave an answer
        // (including "found nothing"); a refusal, a failure or a missing key is NOT "found nothing".
        $result        = null;
        $namesAnswered = false;
        if (self::whyNotAllowed($db, $siteId, 'osNames') === null) {
            $key = self::keyFor($db, $siteId, 'osNames');
            if ($key !== null) {
                $result        = (new OsNames(self::fetcher($db)))->nationOf($postcode, $key);
                $namesAnswered = true;
            }
            unset($key);
            if ($result !== null && $result->ok === true && is_array($result->data) === true && ($result->data['nation'] ?? Nation::NONE) !== Nation::NONE) {
                return $result;
            }
        }
        // 💷 The paid service is asked ONLY when the free one was not used, or used and found nothing.
        //    If the free one FAILED (key refused, no answer) its failure is the answer: the paid
        //    one is not asked in its place (check round 2, F3; the owner's rule is "only if the
        //    free one found nothing").
        if ($namesAnswered === true && ($result === null || $result->ok !== true)) {
            return $result;
        }
        if (self::whyNotAllowed($db, $siteId, 'osPlaces') === null) {
            $key = self::keyFor($db, $siteId, 'osPlaces');
            if ($key === null) {
                return $result ?? Outcome::failed(Outcome::NO_KEY);
            }
            if (self::takePlacesLook($db, $siteId) !== true) {
                // Always the limit's own words, even when the free service found nothing (F2).
                return Outcome::failed(Outcome::TOO_MANY);
            }

            return (new OsPlaces(self::fetcher($db)))->nationOf($postcode, $key);
        }

        return $result;
    }

    /**
     * Why the "Suggest my nation" button cannot be used now, in one plain sentence, or
     * null when it can. It asks only the organisation's own switches, keys and today's
     * count (nothing is sent anywhere, and nothing is counted). The button is usable
     * when OS Names is on with a key it can open, or OS Places is on with a key it may
     * use and today's limit is not yet reached.
     */
    public static function nationSuggestionRefusal(\mysqli $db, int $siteId): ?string
    {
        $states = [
            'osNames'  => self::state($db, $siteId, 'osNames'),
            'osPlaces' => self::state($db, $siteId, 'osPlaces'),
        ];
        if ($states['osNames'] === self::STATE_ON) {
            return null;
        }
        if ($states['osPlaces'] === self::STATE_ON) {
            return self::placesLimitReached($siteId) === true
                ? 'This organisation has made its ' . self::OS_PLACES_PER_DAY . ' Ordnance Survey Places look-ups for today (or the count could not be read), so no suggestion can be asked for until tomorrow.'
                : null;
        }
        $all = array_values($states);
        $to  = 'Admin, Integrations, UK government services';
        if (in_array(self::STATE_UNREADABLE, $all, true) === true) {
            return 'The settings for the Ordnance Survey services could not be read, so no suggestion can be asked for.';
        }
        if (in_array(self::STATE_NO_KEY, $all, true) === true) {
            return 'An Ordnance Survey service is switched on but there is no key it may use, so no suggestion can be asked for. Add a key at Admin, Integrations, Geocoding.';
        }
        if (in_array(self::STATE_OFF, $all, true) === true) {
            return 'The Ordnance Survey services are switched off for this organisation, so no suggestion can be asked for. Switch one on at ' . $to . '.';
        }

        return 'Whoever runs this installation has withheld the Ordnance Survey services, so no suggestion can be asked for.';
    }

    /**
     * The ONE place a postcode becomes a nation SUGGESTION in plain words, for the
     * "Suggest my nation" button on the Public holidays page. It asks
     * `nationForPostcode()` (which applies the switches, the keys and the daily
     * limit) and keeps nothing: not the postcode, not Ordnance Survey's answer
     * beyond the one nation word. It never chooses or saves anything.
     *
     * @return array{ok:bool, nation:?string, sentence:string}  `nation` is England, Scotland, Wales
     *         or Northern Ireland when `ok`; otherwise null with the reason in `sentence`
     */
    public static function nationSuggestion(\mysqli $db, int $siteId, string $postcode): array
    {
        $refusal = self::nationSuggestionRefusal($db, $siteId);
        if ($refusal !== null) {
            return ['ok' => false, 'nation' => null, 'sentence' => $refusal];
        }
        $outcome = self::nationForPostcode($db, $siteId, $postcode);
        if ($outcome === null) {
            return ['ok' => false, 'nation' => null, 'sentence' => 'The Ordnance Survey services cannot be used now, so no suggestion was made.'];
        }
        if ($outcome->ok !== true) {
            return ['ok' => false, 'nation' => null, 'sentence' => match ($outcome->word) {
                Outcome::NOT_VALID => 'That is not a full UK postcode, so nothing was sent. Type it like SW1A 2AA.',
                Outcome::TOO_MANY  => 'This organisation has made its ' . self::OS_PLACES_PER_DAY . ' Ordnance Survey Places look-ups for today (or the count could not be read), so no suggestion was made.',
                default            => $outcome->sentence() . ' No suggestion was made.',
            }];
        }
        $nation = is_array($outcome->data) === true ? (string) ($outcome->data['nation'] ?? Nation::NONE) : Nation::NONE;
        $words  = [
            Nation::ENGLAND          => 'England',
            Nation::SCOTLAND         => 'Scotland',
            Nation::WALES            => 'Wales',
            Nation::NORTHERN_IRELAND => 'Northern Ireland',
        ];
        if (isset($words[$nation]) === true) {
            // The BT letters answered it: nobody was asked, and the page must not say Ordnance Survey was.
            $fromLetters = is_array($outcome->data) === true && ($outcome->data['fromLetters'] ?? false) === true;

            return ['ok' => true, 'nation' => $words[$nation], 'fromLetters' => $fromLetters, 'sentence' => 'Ordnance Survey says that postcode is in ' . $words[$nation] . '.'];
        }

        return ['ok' => false, 'nation' => null, 'sentence' => match ($nation) {
            Nation::OUTSIDE_UK => 'Ordnance Survey says that postcode is outside the four nations of the United Kingdom (for example the Channel Islands or the Isle of Man), so no suggestion was made.',
            Nation::MIXED      => 'Ordnance Survey says that postcode covers more than one nation, so no suggestion was made. Choose the nation yourself.',
            default            => 'Ordnance Survey did not give a nation for that postcode, so no suggestion was made.',
        }];
    }

    // 🧪 =========================================================================
    // Test the connection
    // =========================================================================

    /**
     * Try one service for real, with fixed public example data (never the
     * organisation's postcode), and say what happened in a sentence. It is refused
     * while the service is off for this organisation or withheld by the installation
     * (nothing is sent to an outside company unless the service is on). For OS Places it counts towards today's limit.
     *
     * @return array{ok:bool, word:string, sentence:string}  `word` is an Outcome word, or a refusal word
     */
    public static function test(\mysqli $db, int $siteId, string $service): array
    {
        if (self::isSwitchable($service) !== true) {
            return ['ok' => false, 'word' => 'not-built', 'sentence' => 'That service is not available, so nothing was tried.'];
        }
        // 🚫 Refused while the service is switched off, withheld or unreadable: "Try it"
        //    sends the organisation's key and an example postcode to an outside
        //    company, and the page promises nothing goes there unless the service
        //    is on (check round 1, F3).
        $why = self::whyNotAllowed($db, $siteId, $service);
        if ($why !== null) {
            return ['ok' => false, 'word' => $why, 'sentence' => match ($why) {
                ConnectionSwitch::WHY_WITHHELD => 'Whoever runs this installation has withheld this service, so nothing was tried.',
                ConnectionSwitch::WHY_OFF      => 'This service is switched off for this organisation, so nothing was tried. Switch it on first, then try it.',
                default                        => 'The settings could not be read, so nothing was tried.',
            }];
        }
        $fetcher = self::fetcher($db);
        $key = null;
        if (Catalogue::usesOsKey($service) === true) {
            $key = self::keyFor($db, $siteId, $service);
            if ($key === null) {
                $owner = self::keyOwnerFor($db, $siteId, $service);

                return ['ok' => false, 'word' => 'no-key', 'sentence' => $owner === OsKey::WHOSE_PROBLEM
                    ? 'This organisation\'s own key is stored but cannot be read, so nothing was tried. It is not replaced by the installation\'s key.'
                    : 'There is no key to use, so nothing was tried.'];
            }
        }
        if ($service === 'osPlaces') {
            if (self::takePlacesLook($db, $siteId) !== true) {
                return ['ok' => false, 'word' => 'limit', 'sentence' => 'This organisation has made its ' . self::OS_PLACES_PER_DAY . ' Ordnance Survey Places look-ups for today (or the count could not be read), so nothing was tried.'];
            }
        }
        $outcome = match ($service) {
            'bankHolidays' => (new BankHolidays($fetcher))->test(),
            'govUkSearch'  => (new GovUkSearch($fetcher))->test(),
            'govUkContent' => (new GovUkContent($fetcher))->test(),
            'osNames'      => (new OsNames($fetcher))->test((string) $key),
            default        => (new OsPlaces($fetcher))->test((string) $key),
        };
        unset($key);

        return [
            'ok'       => $outcome->ok,
            'word'     => $outcome->word,
            'sentence' => $outcome->ok === true
                ? 'The connection worked. It was asked about a fixed public example, never about this organisation or anybody in it.'
                : $outcome->sentence() . ' Nothing was kept.',
        ];
    }

    // 🔢 =========================================================================
    // The daily limit for the paid service
    // =========================================================================

    /** Has this organisation used up today's OS Places look-ups? (A rolling day.) */
    public static function placesLimitReached(int $siteId): bool
    {
        return RateLimiter::tooMany(self::placesBucket($siteId), self::OS_PLACES_PER_DAY, 86400);
    }

    /**
     * Take one OS Places look-up for today, BEFORE it is made, and say whether one
     * was left. The organisation's own row is locked while the count is read and
     * the look-up recorded, inside one transaction, so two presses at the same
     * moment cannot both take the last one (check round 1, F7). Any fault answers
     * false: nothing is asked when the count cannot be trusted.
     */
    private static function takePlacesLook(\mysqli $db, int $siteId): bool
    {
        return self::takeDailyLook($db, $siteId, self::placesBucket($siteId), self::OS_PLACES_PER_DAY);
    }

    /**
     * Take one of a day's GOV.UK page checks for this organisation, BEFORE asking GOV.UK, and say whether
     * one was left. The same count-and-record in one locked step as the Places look-up (below); a fault
     * answers false, so nothing is asked when the count cannot be trusted. It begins its own transaction,
     * so a caller must not already be inside one (the one caller, `GovUkDocuments::recheck()`, is not).
     */
    public static function takeGovUkRecheck(\mysqli $db, int $siteId): bool
    {
        return self::takeDailyLook($db, $siteId, 'ukgov:govukrecheck:' . $siteId, self::GOVUK_RECHECKS_PER_DAY);
    }

    /**
     * The one count-and-record: lock the organisation's row, count the rolling day's rows in `$bucket`,
     * refuse at `$max`, else record one and commit. Any fault answers false.
     */
    private static function takeDailyLook(\mysqli $db, int $siteId, string $bucket, int $max): bool
    {
        try {
            $db->begin_transaction();
            $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
            $lock->bind_param('i', $siteId);
            $lock->execute();
            $found = $lock->get_result()->fetch_assoc();
            $lock->close();
            if ($found === null) {
                $db->rollback();

                return false;
            }
            $count = $db->prepare('SELECT COUNT(*) AS `n` FROM `tblApiRateLimits` WHERE `bucket` = ? AND `hitAt` > UTC_TIMESTAMP() - INTERVAL 86400 SECOND');
            $count->bind_param('s', $bucket);
            $count->execute();
            $used = (int) ($count->get_result()->fetch_assoc()['n'] ?? $max);
            $count->close();
            if ($used >= $max) {
                $db->rollback();

                return false;
            }
            $hit = $db->prepare('INSERT INTO `tblApiRateLimits` (`bucket`, `hitAt`) VALUES (?, UTC_TIMESTAMP())');
            $hit->bind_param('s', $bucket);
            $hit->execute();
            $hit->close();
            $db->commit();

            return true;
        } catch (\Throwable) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // The refusal is what matters.
            }

            return false;
        }
    }

    private static function placesBucket(int $siteId): string
    {
        return 'ukgov:osplaces:' . $siteId;
    }

    /** Is this connection's database one a self-test made (its name starts selftest_)? */
    private static function isSelfTestDatabase(\mysqli $db): bool
    {
        try {
            $row = $db->query('SELECT DATABASE() AS `d`')->fetch_assoc();

            return str_starts_with((string) ($row['d'] ?? ''), 'selftest_') === true;
        } catch (\Throwable) {
            return false;
        }
    }
}
