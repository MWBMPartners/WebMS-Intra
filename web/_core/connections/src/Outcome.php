<?php
// Path: web/_core/connections/src/Outcome.php
/**
 * -----------------------------------------------------------------------------
 * Outcome — what we make of an answer, in one fixed word 🏷️
 * -----------------------------------------------------------------------------
 * Every connection ends in one of these: either `ok` with the data it read, or
 * one failure word from the short fixed list below. Pages and logs show the
 * word (or `sentence()`), never anything the service said.
 *
 * AN OUTCOME NEVER HOLDS THE ADDRESS, a header, a key or the service's own
 * error text. Ordnance Survey's key is part of the address it is asked at, so
 * an address in an outcome could be a key on a page. There is nowhere in this
 * class to put one.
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

final class Outcome
{
    public const OK = 'ok';
    public const NO_KEY = 'no-key';
    public const KEY_REFUSED = 'key-refused';
    public const NOT_FOUND = 'not-found';
    public const TOO_MANY = 'too-many';
    public const TOO_SLOW = 'too-slow';
    public const UNREACHABLE = 'unreachable';
    public const NOT_UNDERSTOOD = 'not-understood';
    public const NOT_VALID = 'not-valid';

    /** Every word, and the plain sentence for it. The only text this class can produce. */
    private const SENTENCES = [
        'ok'             => 'It worked.',
        'no-key'         => 'No key has been entered for this service.',
        'key-refused'    => 'The service refused the key. Check it, and that this service is added to the key\'s project.',
        'not-found'      => 'The service has nothing at that place.',
        'too-many'       => 'The service says too many requests were made. Try again later.',
        'too-slow'       => 'The service did not answer in time.',
        'unreachable'    => 'The service could not be reached.',
        'not-understood' => 'The service answered, but not in a form this portal can safely read, so nothing from it was used.',
        'not-valid'      => 'What was asked was not something this service accepts, so nothing was sent.',
    ];

    private function __construct(
        public readonly bool $ok,
        public readonly string $word,
        public readonly mixed $data,
    ) {
    }

    /** Success, holding what was read. */
    public static function success(mixed $data): self
    {
        return new self(true, self::OK, $data);
    }

    /** Failure with one of the fixed words. A word not on the list becomes `not-understood`. */
    public static function failed(string $word): self
    {
        if ($word === self::OK || isset(self::SENTENCES[$word]) !== true) {
            $word = self::NOT_UNDERSTOOD;
        }

        return new self(false, $word, null);
    }

    /** The plain sentence for this outcome. */
    public function sentence(): string
    {
        return self::SENTENCES[$this->word];
    }

    /** @return list<string> Every word there is. */
    public static function words(): array
    {
        return array_keys(self::SENTENCES);
    }
}
