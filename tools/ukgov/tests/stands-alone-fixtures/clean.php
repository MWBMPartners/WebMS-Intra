<?php
// Path: tools/ukgov/tests/stands-alone-fixtures/clean.php
/**
 * THE CLEAN FILE for stands-alone.php. It is never run and is not part of the
 * library. It holds only what the library MAY do, written in the ways most
 * likely to fool a careless check, and must set off no rule at all.
 *
 * A comment may name anything: $_SERVER, global $SETTINGS, getenv('HOME'),
 * Portal\Core\Site, PORTAL_ROOT, eval() and `backticks` are only words here.
 */

declare(strict_types=1);

namespace MWBM\UkServices;

use MWBM\Connections\{Fetcher, Outcome};
use MWBM\Connections\Reading as Read;

final class CleanExample
{
    public const FIRST = 'first', SECOND = 'second';

    private static ?\WeakMap $kept = null;

    /** @var list<string> */
    private array $lines = [];

    public function __construct(private readonly Fetcher $fetcher, private readonly ?Postcode $unused = null)
    {
        // Text is only text: none of these is a call or a variable.
        $this->lines[] = 'the words getenv( and $_SERVER and global $x inside single quotes';
        $this->lines[] = "a new line\n and a name in double quotes: {$this->fetcher::class}";
        self::$kept ??= new \WeakMap();
    }

    /** @return list<string> */
    public function shout(#[\SensitiveParameter] string $secret, \Closure $each): array
    {
        // A closure written on the spot, handed to a function that takes a callback.
        $loud = array_map(static fn (string $line): string => strtoupper($line) . ' (' . 'text in the closure' . ')', $this->lines);
        $quiet = array_map(strtolower(...), $loud);
        try {
            // A closure handed in is called as a method, never as `$each(...)`.
            $each->__invoke(implode(', ', $quiet), strlen($secret));
        } catch (\InvalidArgumentException | \LogicException $refusal) {
            $this->lines[] = Read::plainText($refusal->getMessage(), 20);
        } catch (\Throwable) {
            $this->lines[] = Outcome::UNREACHABLE;
        }

        return $quiet;
    }

    public function parseSomething(string $json): Outcome
    {
        $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        $count = is_array($data) === true ? count($data) : 0;
        $found = match (true) {
            $count === 0 => Outcome::failed(Outcome::NOT_UNDERSTOOD),
            default => Outcome::success(['count' => max(1, min(9, $count))]),
        };
        $address = 'https://example.invalid/' . rawurlencode('a b') . '?' . http_build_query(['q' => 'x'], '', '&', PHP_QUERY_RFC3986);

        return strlen($address) > 0 ? $found : Outcome::failed('nonsense');
    }
}
