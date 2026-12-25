# The UK government services library (`MWBM\UkServices`)

A small library for asking the UK government's public services a question and reading the answer, written for PHP on shared hosting (no Composer, no command line, PHP 8.4 or later) and shaped so that it can be lifted out and used by another product. It was written for this portal (D-291, D-292; plan: `.claude-work/plan-uk-gov-services.md`).

**We are not part of the government, and none of this is needed for the portal to work.** Nothing here may look official: no crown, no GOV.UK styling.

## What is here, and where it lives

| Folder | Holds |
| --- | --- |
| `web/_core/connections/` | The general part (`MWBM\Connections`): `Fetcher` (the one thing an application supplies), `Answer`, `Outcome` (nine fixed words) and `Reading` (turning every way a fetch can fail into one of those words, and reading JSON and text safely). Any later connection, such as the Adventist church list, sits on this too. |
| `web/_core/ukgov/` | The UK services (`MWBM\UkServices`): `Catalogue` (all 17 services, in words), `BankHolidays`, `GovUkSearch`, `GovUkContent`, `OsNames`, `OsPlaces`, and helpers `Postcode`, `Nation`, `GovUkPath`, `OsKeyText`. |
| `tools/ukgov/` | This README and the library's own tests. |
| `tools/fixtures/ukgov/` | The answers the tests use: hand-made ones, and real ones saved on 25 December 2026 (see its README). |
| `tools/stands-alone-reader.php` | The reader of the stand-alone check, shared with the mail library's. |

**Lifting it out** means copying `web/_core/connections/`, `web/_core/ukgov/`, `tools/ukgov/`, `tools/fixtures/ukgov/` and `tools/stands-alone-reader.php`, keeping their places.

## Using it

The application supplies a `Fetcher` (one method, `get(address, maxBytes, seconds, redirects): Answer`) and requires `web/_core/ukgov/autoload.php`. The library opens no connection itself.

```php
require 'web/_core/ukgov/autoload.php';
$holidays = (new MWBM\UkServices\BankHolidays($fetcher))->fetch();   // an Outcome
if ($holidays->ok === true) { /* $holidays->data['scotland'] is a list of date, title, notes, bunting */ }
$nation = (new MWBM\UkServices\OsNames($fetcher))->nationOf('SW1A 2AA', $key);   // data['nation']
```

## The rules it keeps

- **Only a postcode, search words or a GOV.UK page path ever leave it.** `Postcode::normalise()` refuses anything but a full UK postcode BEFORE any request is made, so a house number, a street or a name typed in the wrong box cannot be sent. Ordnance Survey is asked nothing else.
- **An `Outcome` never holds the address.** Ordnance Survey's key travels inside the address it is asked at, so an address in an outcome would be a key on a page. A thrown error's message is never read, for the same reason. The key arrives as an argument marked sensitive and is never stored.
- **No redirects for Ordnance Survey** (a redirect would carry the key somewhere else); at most two for GOV.UK.
- **Text only.** Titles and descriptions come back as plain text with control characters removed. The page's own HTML is never read. A search hit whose link is not a safe GOV.UK path (another website, `..`, `//`, `?`, `\`, `%`) is dropped, and the dropped number is returned.
- **Refuse when unsure.** An answer that is cut off, is not JSON, nests absurdly deep, or lacks a field is `not-understood`, never half used. One bad bank holiday entry refuses the whole list. A country letter or name the reader has no word for is refused, never guessed.
- **The paid service is the portal's to limit.** `OsPlaces` costs money per request; this library does not count. The portal caps it (20 a day for each organisation), and only a button press asks.
- **It reads the Places answer for the country letter only.** A postcode's address list is other people's homes; nothing is copied out of it.

## How it is tested

`php tools/ukgov/tests/run.php` needs PHP only: no database, no server, no outside network. It reads each saved answer through a pretend fetcher, tries damaged and hostile ones, then PLANTS faults (one edit in a copy of the libraries) and demands that the proof meant to catch each goes red. `php tools/ukgov/tests/stands-alone.php` (run by `tools/audit-checks/check_ukgov_stands_alone.py`) reads every file as PHP tokens and demands that nothing reaches for the portal; it proves itself on planted files first.

**What none of this proves:** that the real services answer in the shapes the hand-made fixtures have. "Gate 0" (saving real answers) was part done on 25 December 2026 (#1272): real GOV.UK content answers are saved and tested, but no Ordnance Survey success answer has been seen (no key), no GOV.UK "gone" page has been seen, and no installation has made a live call.
