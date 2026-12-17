<?php

namespace Microscrap\ScrapyardFTDI\Tests\Fixtures;

use Microscrap\ScrapyardFTDI\Mpsse\MpsseExchange;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseLink;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;

/** A link with no USB behind it: keeps every stream it is handed and answers each on the next poll. */
final class ScriptedMpsseLink implements MpsseLink
{
    /** @var list<MpsseStream> every stream submitted, oldest first */
    public array $sent = [];

    /** @var list<string|false> what the engine answers to each stream that reads (false: the stream is lost); once empty, zeros */
    public array $replies = [];

    public int $restarts = 0;

    public bool $closed = false;

    public function submit(MpsseStream $stream, int $hz): MpsseExchange
    {
        $this->sent[] = $stream;

        return new MpsseExchange($stream);
    }

    public function poll(MpsseExchange $exchange, int $wait_us = 0): void
    {
        $length = $exchange->stream->replyLength();
        $reply = $this->replies === [] ? '' : array_shift($this->replies);

        if ($reply === false) {
            $exchange->settle(false);

            return;
        }

        $reply = str_pad($reply, $length, "\0");
        $at = 0;

        foreach ($exchange->stream->replies as $expected) {
            $expected->bytes = $expected->into === 0 ? substr($reply, $at, $expected->length) : '';
            $at += $expected->length;
        }

        $exchange->settle(true);
    }

    public function restart(): bool
    {
        $this->restarts++;

        return true;
    }

    public function error(): string
    {
        return '';
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
