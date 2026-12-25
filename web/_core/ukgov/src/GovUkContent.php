<?php
// Path: web/_core/ukgov/src/GovUkContent.php
/**
 * -----------------------------------------------------------------------------
 * GovUkContent — what GOV.UK says about one of its pages 📄
 * -----------------------------------------------------------------------------
 * Asks GOV.UK's content service about ONE public page and reads only its
 * title, short description, when GOV.UK last changed it, and whether it has
 * been withdrawn. TEXT ONLY: the page's own HTML (its `details`) is never read,
 * so no markup from GOV.UK can reach a member's screen through this class.
 *
 * WHAT LEAVES THE PORTAL: the path of a public page. No key, no person. The
 * service says "you do not need to authenticate", allows about 10 requests a
 * second per client, and its guide says some pages are not yet available
 * through it (those answer `not-found`).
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

use MWBM\Connections\Fetcher;
use MWBM\Connections\Outcome;
use MWBM\Connections\Reading;

final class GovUkContent
{
    /** The one fixed address, without the page's path. */
    public const ADDRESS = 'https://www.gov.uk/api/content';

    public const MAX_BYTES = 1048576;
    public const SECONDS = 15;
    public const REDIRECTS = 2;

    /** A public page used to test the connection. */
    public const EXAMPLE_PATH = '/bank-holidays';

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * What GOV.UK says about a page.
     *
     * @return Outcome On success `['title','description','updatedAt','state']`; `state` is
     *                 `live`, `withdrawn` or `moved`. `updatedAt` is GOV.UK's own date text or ''.
     */
    public function about(string $path): Outcome
    {
        if (GovUkPath::isSafe($path) !== true) {
            return Outcome::failed(Outcome::NOT_VALID);
        }
        $got = Reading::body($this->fetcher, self::ADDRESS . $path, self::MAX_BYTES, self::SECONDS, self::REDIRECTS);
        if ($got->ok !== true) {
            return $got;
        }

        return self::parse((string) $got->data, $path);
    }

    /** Test the connection with a fixed public page. */
    public function test(): Outcome
    {
        $outcome = $this->about(self::EXAMPLE_PATH);

        return $outcome->ok === true ? Outcome::success(null) : $outcome;
    }

    /**
     * Read the answer. The page it describes must be the page asked about.
     * Can be tested alone.
     *
     * @return Outcome On success `['title','description','updatedAt','state']`.
     */
    public static function parse(string $json, string $path): Outcome
    {
        $data = Reading::json($json);
        if ($data === null || array_is_list($data) === true || ($data['base_path'] ?? null) !== $path) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $schema = $data['schema_name'] ?? null;
        if ($schema === 'gone') {
            return Outcome::failed(Outcome::NOT_FOUND);
        }
        $title = Reading::plainText($data['title'] ?? null, 300);
        // A moved page has no title: GOV.UK really answers `"title": null` for a
        // redirect (Gate 0, #1272). Asking for one first made "moved" unreachable.
        if (is_string($schema) !== true || ($title === '' && $schema !== 'redirect')) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $state = 'live';
        if ($schema === 'redirect') {
            $state = 'moved';
        } elseif (is_array($data['withdrawn_notice'] ?? null) === true && $data['withdrawn_notice'] !== []) {
            $state = 'withdrawn';
        }
        $updated = $data['public_updated_at'] ?? ($data['updated_at'] ?? '');
        $updatedText = is_string($updated) === true && preg_match('/^\d{4}-\d{2}-\d{2}T[0-9:.+Z-]{4,32}\z/', $updated) === 1 ? $updated : '';

        return Outcome::success([
            'title'       => $title,
            'description' => Reading::plainText($data['description'] ?? null, 500),
            'updatedAt'   => $updatedText,
            'state'       => $state,
        ]);
    }
}
