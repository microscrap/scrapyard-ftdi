<?php

use GeneralPurposeIO\Digital\DigitalOConnectionManager;
use GeneralPurposeIO\I2C\I2CConnectionManager;
use GeneralPurposeIO\SPI\SPIConnectionManager;
use GeneralPurposeIO\UART\UARTConnectionManager;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\I2C\MpsseI2CConnectionDriver;
use Microscrap\ScrapyardFTDI\Providers\ScrapyardFTDIServiceProvider;
use Microscrap\ScrapyardFTDI\SPI\MpsseSPIConnectionDriver;
use Microscrap\ScrapyardFTDI\UART\FtdiUARTConnectionDriver;
use Voyager\Config\Repository;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\Vessel\ControlPanel;

it('boots ftdi I2C and SPI drivers that share the ftdi DigitalIO driver, and the ftdi UART driver', function () {
    $container = new ControlPanel;
    $container->registerInstance('config', new Repository(['gpio' => ['protocols' => [
        'i2c' => ['default' => 'ftdi'],
        'spi' => ['default' => 'ftdi'],
        'digital-in' => ['default' => 'ftdi'],
        'uart' => ['default' => 'ftdi'],
    ]]]));
    $digital = new DigitalOConnectionManager($container);
    $i2c = new I2CConnectionManager($container);
    $spi = new SPIConnectionManager($container);
    $uart = new UARTConnectionManager($container);

    $app = $this->createMock(FrameworkCore::class);
    $app->method('make')->willReturnCallback(fn (string $abstract): object => match ($abstract) {
        DigitalOConnectionManager::class => $digital,
        I2CConnectionManager::class => $i2c,
        SPIConnectionManager::class => $spi,
        UARTConnectionManager::class => $uart,
    });

    (new ScrapyardFTDIServiceProvider($app))->boot();

    $i2c_driver = $i2c->driver();
    $spi_driver = $spi->driver();

    expect($i2c_driver)->toBeInstanceOf(MpsseI2CConnectionDriver::class)
        ->and($spi_driver)->toBeInstanceOf(MpsseSPIConnectionDriver::class)
        ->and($digital->driver())->toBeInstanceOf(MpsseDigitalIOConnectionDriver::class)
        ->and((new ReflectionProperty($i2c_driver, 'digital'))->getValue($i2c_driver))->toBe($digital->driver())
        ->and((new ReflectionProperty($spi_driver, 'digital'))->getValue($spi_driver))->toBe($digital->driver())
        ->and($uart->driver())->toBeInstanceOf(FtdiUARTConnectionDriver::class);
});
