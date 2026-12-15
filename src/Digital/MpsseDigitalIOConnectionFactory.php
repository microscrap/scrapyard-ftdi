<?php

namespace Microscrap\ScrapyardFTDI\Digital;

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Digital\DigitalIOConnectionFactory;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseDevice;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;

class MpsseDigitalIOConnectionFactory extends DigitalIOConnectionFactory
{
    public function __construct(string $device, MpsseDigitalIOConnectionDriver $driver)
    {
        parent::__construct($device, $driver);
    }

    protected function device(): MpsseDevice
    {
        return MpsseDevice::from($this->device);
    }

    /** Pins have no clock; the engine gets 1 MHz. */
    protected function getHandle(): MpsseEngine
    {
        return MpsseEngine::open($this->device(), MpsseMode::PINS, 1_000_000, error: $error)
            ?? throw new DigitalIOException("MPSSE pins on [{$this->device}] could not be opened. {$error}");
    }
}
