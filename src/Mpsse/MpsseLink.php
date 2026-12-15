<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

/** What carries a stream to the engine and its replies back. */
interface MpsseLink
{
    /** Starts carrying $stream; $hz is the clock its bytes run at. */
    public function submit(MpsseStream $stream, int $hz): MpsseExchange;

    /** Moves $exchange along, waiting at most $wait_us for USB; settles it once every reply is in, or once it is lost. */
    public function poll(MpsseExchange $exchange, int $wait_us = 0): void;

    /** Puts the engine back at its first command, with nothing left over from before; its pins and clock are unset after it. */
    public function restart(): bool;

    public function error(): string;

    public function close(): void;
}
