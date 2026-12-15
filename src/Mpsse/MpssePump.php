<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

use Closure;
use Fiber;
use LogicException;
use Voyager\Contracts\IOPools\Loop as LoopInterface;
use Voyager\Contracts\IOPools\LoopResources\Timer;

/**
 * One engine's USB traffic on the event loop, taken in turns: first in first out, one holder at a time.
 * - exclusive() waits for its turn (borrowing the loop, or suspending a fiber) and holds the engine while its body
 *   runs. Called again from the stack that holds the turn, it runs the body at once: the turn is already that stack's.
 * - exchange() and pause() let the loop turn while they wait, for a holder in a fiber.
 * - The timer lives while any turn is held or waiting, not only while a transfer is in flight: a fiber granted its
 *   turn is resumed on a loop turn, and until() with no timer left cancels waiting fibers instead of turning.
 * Every wait is LoopInterface::until(), which never flushes promise callbacks inside a fiber: a job fiber runs no one
 * else's code.
 */
final class MpssePump
{
    /** @var list<MpsseTurn> */
    private array $turns = [];

    private ?MpsseTurn $holder = null;

    private ?MpsseExchange $inflight = null;

    private ?Timer $ticker = null;

    public function __construct(
        private readonly LoopInterface $loop,
        private readonly MpsseLink $link,
    ) {}

    /** Runs $body once every turn taken before this one has finished; no other turn starts until it returns. */
    public function exclusive(Closure $body): mixed
    {
        $fiber = Fiber::getCurrent();

        if ($this->heldBy($fiber)) {
            return $body();                 // the holder's own nested call: the turn is already its
        }

        $turn = $this->turns[] = new MpsseTurn($fiber);
        $this->grant();
        $this->keepTicking();
        $this->loop->until(fn (): bool => $turn->granted || $this->heldBy($fiber));

        if (! $turn->granted) {
            // main stack only: a loop callback ran while a turn further down this stack waited, and that turn came up
            // first. The wire is this stack's now; waiting for that turn to end would wait for this callback to return.
            $this->turns = array_values(array_filter($this->turns, fn (MpsseTurn $waiting): bool => $waiting !== $turn));

            return $body();
        }

        try {
            return $body();
        } finally {
            $this->holder = null;
            $this->grant();
        }
    }

    /** Inside exclusive(): carries $stream while the loop turns. */
    public function exchange(MpsseStream $stream, int $hz): bool
    {
        $this->ensureHeld();

        $exchange = $this->link->submit($stream, $hz);

        if (! $exchange->done) {
            $this->inflight = $exchange;
            $this->keepTicking();
            $this->loop->until(fn (): bool => $exchange->done);
        }

        return $exchange->carried;
    }

    /** Inside exclusive(): keeps the turn for at least $microseconds while the loop turns. */
    public function pause(int $microseconds): void
    {
        $this->ensureHeld();

        $over = hrtime(true) + $microseconds * 1_000;
        $this->keepTicking();
        $this->loop->until(fn (): bool => hrtime(true) >= $over);
    }

    public function idle(): bool
    {
        return is_null($this->holder) && $this->turns === [];
    }

    /** Waits (borrowing the loop, or suspending a fiber) until no turn is held or waiting. */
    public function quiesce(): void
    {
        if (! $this->idle()) {
            $this->loop->until(fn (): bool => $this->idle());
        }
    }

    private function ensureHeld(): void
    {
        if (is_null($this->holder)) {
            throw new LogicException('The MPSSE pump carries traffic only inside exclusive().');
        }
    }

    /** Whether the turn now held belongs to $fiber's stack (null: the main stack). */
    private function heldBy(?Fiber $fiber): bool
    {
        return ! is_null($this->holder) && $this->holder->fiber === $fiber;
    }

    private function keepTicking(): void
    {
        $this->ticker ??= $this->loop->every(0.001, fn () => $this->tick(), 'mpsse-pump:'.spl_object_id($this));
    }

    private function grant(): void
    {
        if (is_null($this->holder) && $this->turns !== []) {
            $this->holder = array_shift($this->turns);
            $this->holder->granted = true;
        }
    }

    private function tick(): void
    {
        $exchange = $this->inflight;

        if (is_null($exchange)) {
            if ($this->idle()) {
                $this->ticker?->cancel();
                $this->ticker = null;
            }

            return;
        }

        $this->link->poll($exchange);

        if ($exchange->done) {
            $this->inflight = null;
        }
    }
}
