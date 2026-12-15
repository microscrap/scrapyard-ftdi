<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

use Ftdi\FTDITransferControl;

/** One stream on its way over USB. */
final class MpsseExchange
{
    /** @var list<string|array{int, int}> parts of the stream not handed to USB yet */
    public array $unsent;

    /** @var list<array{FTDITransferControl, int}> transfers under way, oldest first, with the bytes each must move */
    public array $sending = [];

    /** @var list<non-empty-list<MpsseReply>> reads not asked of USB yet */
    public array $unread;

    public ?FTDITransferControl $reading = null;

    /** @var list<MpsseReply> what $reading brings */
    public array $awaited = [];

    /** When it counts as lost, unless something moves before. */
    public float $deadline = 0.0;

    public bool $done = false;

    /** Once done: whether every byte went out and every reply came in. */
    public bool $carried = false;

    public function __construct(
        public readonly MpsseStream $stream,
        /** Seconds without anything moving that a lost exchange takes. */
        public readonly float $patience = 0.0,
    ) {
        [$this->unsent, $this->unread] = [$stream->out, $stream->reads()];
    }

    public function settle(bool $carried): void
    {
        [$this->done, $this->carried] = [true, $carried];
    }
}
