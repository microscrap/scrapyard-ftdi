<?php

namespace Microscrap\ScrapyardFTDI\Providers;

use GeneralPurposeIO\Digital\DigitalOConnectionManager;
use GeneralPurposeIO\I2C\I2CConnectionManager;
use GeneralPurposeIO\SPI\SPIConnectionManager;
use GeneralPurposeIO\UART\UARTConnectionManager;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\I2C\MpsseI2CConnectionDriver;
use Microscrap\ScrapyardFTDI\SPI\MpsseSPIConnectionDriver;
use Microscrap\ScrapyardFTDI\UART\FtdiUARTConnectionDriver;
use Voyager\NutsAndBolts\ServiceProvider;

class ScrapyardFTDIServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->bootDigitalIO();
        $this->bootI2C();
        $this->bootSPI();
        $this->bootUART();
    }

    private function bootDigitalIO(): void
    {
        /** @var DigitalOConnectionManager $manager */
        $manager = $this->app->make(DigitalOConnectionManager::class);
        $manager->extend('ftdi', fn () => new MpsseDigitalIOConnectionDriver);
    }

    private function bootUART(): void
    {
        /** @var UARTConnectionManager $manager */
        $manager = $this->app->make(UARTConnectionManager::class);
        $manager->extend('ftdi', fn () => new FtdiUARTConnectionDriver);
    }

    /** The ftdi SPI driver shares each engine with the ftdi DigitalIO driver built above, as I2C does. */
    private function bootSPI(): void
    {
        /** @var SPIConnectionManager $manager */
        $manager = $this->app->make(SPIConnectionManager::class);
        $manager->extend('ftdi', fn () => new MpsseSPIConnectionDriver($this->app->make(DigitalOConnectionManager::class)->driver('ftdi')));
    }

    /** The ftdi I2C driver shares each engine with the ftdi DigitalIO driver built just above. */
    private function bootI2C(): void
    {
        /** @var I2CConnectionManager $manager */
        $manager = $this->app->make(I2CConnectionManager::class);
        $manager->extend('ftdi', fn () => new MpsseI2CConnectionDriver($this->app->make(DigitalOConnectionManager::class)->driver('ftdi')));
    }
}
