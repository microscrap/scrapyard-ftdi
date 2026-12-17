<?php

namespace Microscrap\ScrapyardFTDI\I2C;

use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\I2C\I2CConnectionFactory;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseDevice;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;

class MpsseI2CConnectionFactory extends I2CConnectionFactory
{
    public int $speed = 400_000;

    public function __construct(string $device, MpsseI2CConnectionDriver $driver)
    {
        parent::__construct($device, $driver);
    }

    /** The bus clock in Hz. */
    public function speed(int $hz): static
    {
        $this->speed = $hz;

        return $this;
    }

    protected function device(): MpsseDevice
    {
        return MpsseDevice::from($this->device);
    }

    protected function getHandle(): MpsseEngine
    {
        return MpsseEngine::open($this->device(), MpsseMode::I2C, $this->speed, error: $error)
            ?? throw new I2CException("MPSSE I2C on [{$this->device}] could not be opened. {$error}");
    }
}
