<?php

namespace Microscrap\ScrapyardFTDI\Tests\Fixtures;

use Closure;
use GeneralPurposeIO\Digital\DigitalOutputTransport;

/** An output some other driver holds: each write is told to $tell. */
final class LoggedLine extends DigitalOutputTransport
{
    private bool $level = false;

    public function __construct(
        private readonly Closure $tell,
    ) {
        parent::__construct(25);
    }

    public function read(): bool
    {
        return $this->level;
    }

    public function write(bool $state): bool
    {
        ($this->tell)($state);

        return $this->level = $state;
    }

    protected function release(): void {}
}
