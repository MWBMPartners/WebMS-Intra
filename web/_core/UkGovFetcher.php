<?php
// Path: _core/UkGovFetcher.php
/**
 * -----------------------------------------------------------------------------
 * The portal's way of asking a UK government service 🌐 (D-291)
 * -----------------------------------------------------------------------------
 * The UK services library (`_core/ukgov/`) opens no connection of its own. It is
 * handed a "fetcher" and asks that. This is the one the portal hands it: a thin
 * wrapper round `SafeFetch::get()`, which refuses private networks, pins the
 * address it checked, limits time and size, and sets nothing that could ask for
 * Brotli (#716).
 *
 * WHAT IS SET HERE AND WHY
 *   - https only. Nothing is ever asked in the clear.
 *   - the library says how many seconds, how many bytes and how many redirects.
 *     For Ordnance Survey it says no redirects at all: its key is in the address,
 *     and a redirect would carry the key to wherever it pointed.
 *   - purpose "government service", so the User-Agent says what the request is for.
 *   - SafeFetch cannot send a header, which is why Ordnance Survey's key travels
 *     in the address (as that service allows).
 *
 * THE NET UNDER THE TESTS. A database named `selftest_...` never reaches a real
 * service (the guard `ExchangeRates` has): an address is answered only where a
 * test has pointed its host at a stand-in in `$selfTestBases`; any other address
 * gets "unreachable" and nothing is sent. With a stand-in set, the library's own
 * address (`https://api.os.uk/path?query`) is rewritten to the stand-in's base
 * with the same path and query, so the test sees exactly what the library built.
 * What that does NOT exercise is the certificate check and the https-only rule
 * (a plain-HTTP stand-in cannot); `tools/safefetch-selftest.php` covers those.
 *
 * WHAT IT NEVER DOES: log or keep an address, which holds a key.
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

use MWBM\Connections\Answer;
use MWBM\Connections\Fetcher;

final class UkGovFetcher implements Fetcher
{
    /**
     * 🧪 TEST ONLY. Host name => base address of a stand-in (for example
     * `['api.os.uk' => 'http://ukgov.test']`). Empty in the running portal.
     *
     * @var array<string, string>
     */
    public static array $selfTestBases = [];

    /**
     * @param string $purpose The words the User-Agent says the request is for.
     *                        Other connections (the Adventist church list, the
     *                        Catholic calendar) use this same wrapper with their
     *                        own words; the default is unchanged.
     */
    public function __construct(
        private readonly bool $isSelfTestDatabase = false,
        private readonly string $purpose = 'government service',
    ) {
    }

    public function get(string $address, int $maxBytes, int $seconds, int $redirects): Answer
    {
        $parts = parse_url($address);
        if (is_array($parts) === false || ($parts['scheme'] ?? '') !== 'https' || is_string($parts['host'] ?? null) === false) {
            return new Answer(0, '', 'unreachable');
        }
        $httpsOnly = true;
        if ($this->isSelfTestDatabase === true) {
            $base = self::$selfTestBases[$parts['host']] ?? null;
            if ($base === null) {
                // 🛡️ A test never reaches a real service.
                return new Answer(0, '', 'unreachable');
            }
            $address   = rtrim($base, '/') . ($parts['path'] ?? '/') . (isset($parts['query']) === true ? '?' . $parts['query'] : '');
            $httpsOnly = false;
        } elseif (self::$selfTestBases !== []) {
            // A stand-in set outside a self-test database is a mistake; refuse rather than guess.
            return new Answer(0, '', 'unreachable');
        }
        try {
            $got = SafeFetch::get($address, [
                'maxBytes'       => $maxBytes,
                'timeoutSeconds' => $seconds,
                'maxRedirects'   => $redirects,
                'httpsOnly'      => $httpsOnly,
                'accept'         => 'application/json',
                'purpose'        => $this->purpose,
            ]);
        } catch (\Throwable) {
            return new Answer(0, '', 'unreachable');
        }
        if ($got['ok'] === true) {
            return new Answer(200, (string) $got['body'], '');
        }
        $message = (string) $got['message'];
        if ($got['capped'] === true) {
            return new Answer(0, '', 'too-big');
        }
        if (str_contains($message, 'too long') === true) {
            return new Answer(0, '', 'too-slow');
        }
        if ((int) $got['status'] > 0 && $message !== SafeFetch::REFUSED_MESSAGE && str_contains($message, 'could not be reached') === false) {
            // A real answer that was not a 200 (or a redirect we did not follow): the status says what it was.
            return new Answer((int) $got['status'], '', '');
        }

        return new Answer(0, '', 'unreachable');
    }
}
