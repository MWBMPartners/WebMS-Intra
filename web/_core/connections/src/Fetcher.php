<?php
// Path: web/_core/connections/src/Fetcher.php
/**
 * -----------------------------------------------------------------------------
 * Fetcher — how the library asks for an address 🔌
 * -----------------------------------------------------------------------------
 * The library never opens a connection. The application hands it one of these,
 * and the library asks it for an address. The application's fetcher decides
 * everything about HOW: which safety rules apply, which servers may be
 * reached, what the request looks like on the wire.
 *
 * WHAT THE LIBRARY PROMISES IN RETURN
 *   - It asks only for `https` addresses it built itself from fixed text and a
 *     checked value. An application may refuse anything else.
 *   - It passes the limits it wants (how many bytes, how many seconds, how many
 *     redirects). Ordnance Survey's key travels INSIDE the address, so those
 *     services are always asked with zero redirects: a redirect would carry
 *     the key to wherever it pointed.
 *   - It never keeps, prints or returns the address afterwards.
 *
 * WHAT A FETCHER MUST DO. Answer with an `Answer`; never throw the address
 * into a message. If it throws anyway, the library treats it as "could not be
 * reached" and does not read the message, because that message may hold the
 * address, and the address may hold a key.
 *
 * @package   MWBM\Connections
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace MWBM\Connections;

interface Fetcher
{
    /**
     * Ask for one address and give back what came of it.
     *
     * @param string $address   A complete https address.
     * @param int    $maxBytes  The most of the reply to read; more than this is `too-big`.
     * @param int    $seconds   The whole time allowed.
     * @param int    $redirects How many redirects may be followed (0 = none).
     */
    public function get(string $address, int $maxBytes, int $seconds, int $redirects): Answer;
}
