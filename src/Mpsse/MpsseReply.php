<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

/** Bytes the engine will answer with, in the order they were asked for: kept here, or stored at an address. */
final class MpsseReply
{
    /** What came in, once the stream was carried; stays empty when the bytes went to an address. */
    public string $bytes = '';

    public function __construct(
        public readonly int $length,
        public readonly int $into = 0,
    ) {}

    /** For a reply of I2C acknowledge bits, one a byte: whether the chip pulled every one of them low. */
    public function acknowledged(): bool
    {
        return ($this->bytes & str_repeat("\x01", $this->length)) === str_repeat("\x00", $this->length);
    }
}
