<?php
// Path: web/_core/ukgov/src/Catalogue.php
/**
 * -----------------------------------------------------------------------------
 * Catalogue — every UK government service we know of, in plain words 📚
 * -----------------------------------------------------------------------------
 * The three families the owner named (Ordnance Survey, the Scottish Government
 * and GOV.UK) list 17 services between them. FIVE are built; the other twelve
 * are LISTED, each with the plain reason it is not. The portal's page prints
 * these words and writes none of its own, so what the page says about a
 * service, what it costs and what it sends is written once, here, next to
 * the code that does it.
 *
 * Each entry:
 *   name, family       what it is called, and which family of the three
 *   built              true for the five that can be switched on
 *   whyNot, detail     for the others: the short line the page shows, and the
 *                      longer reason. Both empty for a built service.
 *   needsKey           whether a key from the service is needed
 *   cost, limits       in words, with the date a price was found where there is one
 *   sends              exactly what leaves the portal when it is used
 *   usedFor            what it is for HERE
 *   aboutPeople        whether it is about a person: for the two Ordnance
 *                      Survey services, only the organisation's postcode
 *
 * NOTHING HERE IS A SETTING. Whether an organisation may use a service is the
 * portal's decision, made elsewhere. A service not marked `built` has no
 * switch, ever, until it is built.
 *
 * We are not part of the government, and none of these services is needed for
 * the portal to work. Nothing printed from here may look official.
 *
 * SOURCES, said so that the words are not read as more than they are: the
 * services' own guides and the government's API catalogue, with the prices and
 * the limits of the Ordnance Survey services found by web search and NOT yet
 * confirmed against a real account ("Gate 0" in the plan).
 *
 * @package   MWBM\UkServices
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace MWBM\UkServices;

final class Catalogue
{
    /** The three families, in the order a page shows them. */
    public const FAMILIES = ['Ordnance Survey', 'Scottish Government', 'GOV.UK website'];

    /**
     * Every service, by key.
     *
     * @var array<string, array{name:string, family:string, built:bool, whyNot:string, detail:string, needsKey:bool, cost:string, limits:string, sends:string, usedFor:string, aboutPeople:string}>
     */
    public const SERVICES = [
        'bankHolidays' => [
            'name' => 'Bank Holidays',
            'family' => 'GOV.UK website',
            'built' => true,
            'whyNot' => '',
            'detail' => '',
            'needsKey' => false,
            'cost' => 'Free.',
            'limits' => 'GOV.UK lets others keep the list for an hour; this portal asks about once a day.',
            'sends' => 'Nothing but the request for the published list.',
            'usedFor' => 'The UK public holidays feature: the list of bank holidays for England and Wales, Scotland and Northern Ireland.',
            'aboutPeople' => 'No person\'s details',
        ],
        'govUkSearch' => [
            'name' => 'GOV.UK Search',
            'family' => 'GOV.UK website',
            'built' => true,
            'whyNot' => '',
            'detail' => '',
            'needsKey' => false,
            'cost' => 'Free.',
            'limits' => 'GOV.UK\'s guide states no limit. It refuses a question it does not recognise.',
            'sends' => 'The words an administrator types into the search box. The box says not to type anybody\'s name.',
            'usedFor' => '"Add a GOV.UK page" in Documents: find the Gift Aid, DBS or safeguarding page to link to.',
            'aboutPeople' => 'None intended',
        ],
        'govUkContent' => [
            'name' => 'GOV.UK Content',
            'family' => 'GOV.UK website',
            'built' => true,
            'whyNot' => '',
            'detail' => '',
            'needsKey' => false,
            'cost' => 'Free. No sign-in is needed.',
            'limits' => 'About 10 requests a second for each client. GOV.UK says some pages are not yet available through it.',
            'sends' => 'The path of a public GOV.UK page.',
            'usedFor' => '"Add a GOV.UK page" in Documents: the page\'s title, when GOV.UK last changed it, and whether it was withdrawn.',
            'aboutPeople' => 'No person\'s details',
        ],
        'osNames' => [
            'name' => 'Ordnance Survey Names',
            'family' => 'Ordnance Survey',
            'built' => true,
            'whyNot' => '',
            'detail' => '',
            'needsKey' => true,
            'cost' => 'Free, with a key. Ordnance Survey\'s own guides disagree on whether a key from a free plan is enough; the first real test settles it.',
            'limits' => 'About 600 requests a minute for each project. Great Britain only: Northern Ireland postcodes are not found.',
            'sends' => 'The organisation\'s postcode and the key, and nothing else. If the organisation is run from somebody\'s home, that is the postcode of that home.',
            'usedFor' => 'The Suggest my nation button on the Public holidays page: it suggests which nation an organisation is in, so the right public holidays list can be chosen. The administrator still chooses and confirms.',
            'aboutPeople' => 'The organisation\'s postcode',
        ],
        'osPlaces' => [
            'name' => 'Ordnance Survey Places',
            'family' => 'Ordnance Survey',
            'built' => true,
            'whyNot' => '',
            'detail' => '',
            'needsKey' => true,
            'cost' => 'Paid: about 3p a request plus VAT (£0.0294, found 22 December 2026; check Ordnance Survey\'s own page for today\'s price). The free allowance on its plans does not cover it. Free for public-sector members.',
            'limits' => 'About 600 requests a minute for each project. Ordnance Survey says it may not suit Northern Ireland. This portal allows 20 a day for each organisation, and only when a button is pressed.',
            'sends' => 'The organisation\'s postcode and the key, and nothing else. If the organisation is run from somebody\'s home, that is the postcode of that home.',
            'usedFor' => 'The Suggest my nation button on the Public holidays page, when the free service found nothing or is not switched on. Each press that reaches it is a small charge from Ordnance Survey.',
            'aboutPeople' => 'The organisation\'s postcode',
        ],
        'notify' => [
            'name' => 'GOV.UK Notify',
            'family' => 'GOV.UK website',
            'built' => false,
            'whyNot' => 'Only for public bodies.',
            'detail' => 'Charities and housing associations are not among those who may use it. It would receive names, numbers and message text. Every message must fit a template made in Notify, so it could not simply replace the mail and text routes already here.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'pay' => [
            'name' => 'GOV.UK Pay',
            'family' => 'GOV.UK website',
            'built' => false,
            'whyNot' => 'Only for public bodies.',
            'detail' => 'It is for the public sector; commercial use is barred. It would have to sit inside the payments part as a provider of its own.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'govUkOrganisations' => [
            'name' => 'GOV.UK Organisations',
            'family' => 'GOV.UK website',
            'built' => false,
            'whyNot' => 'Lists government departments. Nothing in this portal uses it.',
            'detail' => 'No use was found for it.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'dataGovUk' => [
            'name' => 'Data.gov.uk (published data sets)',
            'family' => 'GOV.UK website',
            'built' => false,
            'whyNot' => 'Finds published data sets. Nothing in this portal uses it.',
            'detail' => 'No use was found for it.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'osMaps' => [
            'name' => 'Ordnance Survey Maps',
            'family' => 'Ordnance Survey',
            'built' => false,
            'whyNot' => 'Not available yet: a map drawn with it would show the key to everybody who looks.',
            'detail' => 'The browser would fetch the map squares itself, giving Ordnance Survey each viewer\'s internet address, with the key visible in the page. The maps already here work without a key.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'osVectorTile' => [
            'name' => 'Ordnance Survey Vector Tiles',
            'family' => 'Ordnance Survey',
            'built' => false,
            'whyNot' => 'Not available yet: a map drawn with it would show the key to everybody who looks.',
            'detail' => 'The same reason as Ordnance Survey Maps.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'osFeatures' => [
            'name' => 'Ordnance Survey Features',
            'family' => 'Ordnance Survey',
            'built' => false,
            'whyNot' => 'For map-making and data work. Nothing in this portal uses it.',
            'detail' => 'No use was found for it.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'osLinkedIdentifiers' => [
            'name' => 'Ordnance Survey Linked Identifiers',
            'family' => 'Ordnance Survey',
            'built' => false,
            'whyNot' => 'For map-making and data work. Nothing in this portal uses it.',
            'detail' => 'No use was found for it.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'osDownload' => [
            'name' => 'Ordnance Survey Downloads',
            'family' => 'Ordnance Survey',
            'built' => false,
            'whyNot' => 'Copies whole data sets. This portal asks for one place at a time instead.',
            'detail' => 'Whole data sets are very large and reissued several times a year, to answer a question one small request answers.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'osOAuth2' => [
            'name' => 'Ordnance Survey sign-in (OAuth 2)',
            'family' => 'Ordnance Survey',
            'built' => false,
            'whyNot' => 'A way of signing in to the other Ordnance Survey services, not a service of its own.',
            'detail' => 'It is only useful for maps drawn in a browser, which are not built.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'statisticsGovScot' => [
            'name' => 'Statistics.gov.scot',
            'family' => 'Scottish Government',
            'built' => false,
            'whyNot' => 'Being replaced by data.gov.scot.',
            'detail' => 'The Scottish Government says data.gov.scot will replace it. Building on it now would be work to throw away.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
        'geoNetwork' => [
            'name' => 'Scottish spatial data catalogue',
            'family' => 'Scottish Government',
            'built' => false,
            'whyNot' => 'A catalogue of map data. Nothing in this portal uses it.',
            'detail' => 'No use was found for it. It describes data sets; it does not hold places.',
            'needsKey' => false,
            'cost' => 'Not applicable.',
            'limits' => 'Not applicable.',
            'sends' => 'Nothing: it is not built.',
            'usedFor' => 'Nothing yet.',
            'aboutPeople' => 'Not applicable',
        ],
    ];

    /** @return list<string> Every service key, in the order above. */
    public static function keys(): array
    {
        return array_keys(self::SERVICES);
    }

    /** @return list<string> The keys of the services that are built. */
    public static function built(): array
    {
        $keys = [];
        foreach (self::SERVICES as $key => $service) {
            if ($service['built'] === true) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /** One entry, or null for a key that is not in the catalogue. */
    public static function get(string $key): ?array
    {
        return self::SERVICES[$key] ?? null;
    }

    /** Is this a service that is built and may therefore be switched on at all? */
    public static function isBuilt(string $key): bool
    {
        return (self::SERVICES[$key]['built'] ?? false) === true;
    }

    /** The key of the service that needs an Ordnance Survey key (the two OS ones share one). */
    public static function usesOsKey(string $key): bool
    {
        return $key === 'osNames' || $key === 'osPlaces';
    }
}
