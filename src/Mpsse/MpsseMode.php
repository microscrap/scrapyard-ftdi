<?php

namespace Microscrap\ScrapyardFTDI\Mpsse;

use GeneralPurposeIO\Contracts\SPI\SPIMode;

/** What an interface's MPSSE engine is opened for. */
enum MpsseMode: string
{
    case SPI_0 = 'spi0';
    case SPI_1 = 'spi1';
    case SPI_2 = 'spi2';
    case SPI_3 = 'spi3';
    case I2C = 'i2c';
    case PINS = 'pins';

    public static function spi(SPIMode $mode): self
    {
        return match ($mode) {
            SPIMode::MODE_0 => self::SPI_0,
            SPIMode::MODE_1 => self::SPI_1,
            SPIMode::MODE_2 => self::SPI_2,
            SPIMode::MODE_3 => self::SPI_3,
        };
    }

    /** The clock line between conversations. */
    public function clockIdlesHigh(): bool
    {
        return $this !== self::SPI_0 && $this !== self::SPI_1;
    }

    /**
     * The clock line between bytes. The engine changes data on one edge and samples on the other, always starting from
     * the same level; modes 1 and 3 idle at the opposite one, so each selection opens and ends with one clock edge.
     */
    public function clockWorksHigh(): bool
    {
        return $this === self::SPI_1 || $this === self::SPI_2;
    }
}
