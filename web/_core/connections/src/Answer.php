<?php
// Path: web/_core/connections/src/Answer.php
/**
 * -----------------------------------------------------------------------------
 * Answer — what a fetch came back with 📨
 * -----------------------------------------------------------------------------
 * A plain holder: the HTTP status, the body, and — when no reply was read at
 * all — a one-word reason. It holds no address and no header, so there is
 * nothing in it that could leak a key.
 *
 * `status` is 0 when no reply was read. `reason` then says why:
 *   `too-slow`    the time ran out
 *   `unreachable` no connection, refused, certificate or name problem
 *   `too-big`     the reply was larger than the limit asked for
 * (Anything else is treated as `unreachable`.) For a real reply `reason` is ''.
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

final class Answer
{
    /** The reasons a fetch may give when it read no reply. */
    public const REASONS = ['too-slow', 'unreachable', 'too-big'];

    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly string $reason = '',
    ) {
    }
}
