<?php

namespace Microscrap\ScrapyardFTDI\Digital;

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Digital\DigitalOutputTransport;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;

class MpsseDigitalOutputTransport extends DigitalOutputTransport
{
    public function __construct(
        int $pin,
        protected readonly MpsseEngine $engine,
    ) {
        parent::__construct($pin);
    }

    /** Whether $engine moves this pin, so a transaction there takes it into its own stream. */
    public function sharesEngine(MpsseEngine $engine): bool
    {
        $this->ensureOpen();

        return $this->engine === $engine;
    }

    public function read(): bool
    {
        $this->ensureOpen();

        return $this->engine->turn(function (): bool {
            $levels = $this->engine->levels($stream = new MpsseStream);

            return $this->engine->send($stream) ? MpsseEngine::levelIn($levels, $this->pin) : throw DigitalIOException::pinsReadFailed($this->pin);
        });
    }

    /** Sets the pin and reads it back: whether the line is at that level. */
    public function write(bool $state): bool
    {
        $this->ensureOpen();

        return $this->engine->turn(function () use ($state): bool {
            $this->engine->level($stream = new MpsseStream, $this->pin, $state);
            $levels = $this->engine->levels($stream);

            return $this->engine->send($stream) && MpsseEngine::levelIn($levels, $this->pin) === $state;
        });
    }

    /** The engine belongs to the connection; disconnect() closes it. */
    protected function release(): void {}
}
