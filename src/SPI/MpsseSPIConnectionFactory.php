<?php

namespace Microscrap\ScrapyardFTDI\SPI;

use GeneralPurposeIO\Contracts\SPI\SPIEndianness;
use GeneralPurposeIO\Contracts\SPI\SPIException;
use GeneralPurposeIO\SPI\SPIConnectionFactory;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseDevice;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;

class MpsseSPIConnectionFactory extends SPIConnectionFactory
{
    protected bool $loopback = false;

    public function __construct(string $device, MpsseSPIConnectionDriver $driver)
    {
        parent::__construct($device, $driver);
    }

    /** A chip select belongs to each slave (device()); the connection keeps whatever is set here unused. */
    public function chipSelect(int $chip_select): static
    {
        $this->chip_select = $chip_select;

        return $this;
    }

    /** Every byte sent comes back in, inside the chip: for trying a board with nothing wired to it. */
    public function loopback(bool $on = true): static
    {
        $this->loopback = $on;

        return $this;
    }

    public function getHandle(): MpsseEngine
    {
        return MpsseEngine::open(
            $this->device(),
            MpsseMode::spi($this->spi_mode),
            $this->speed,
            $this->endianness === SPIEndianness::LSB,
            $this->loopback,
            $error,
        ) ?? throw SPIException::couldNotOpenMpsseContext($this->device, (string) $error);
    }

    protected function device(): MpsseDevice
    {
        return MpsseDevice::from($this->device);
    }
}
