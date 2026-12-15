<?php

namespace Microscrap\ScrapyardFTDI\I2C;

use Fiber;
use GeneralPurposeIO\Contracts\I2C\I2CException;
use GeneralPurposeIO\Contracts\NutsAndBolts\BusJob;
use GeneralPurposeIO\I2C\I2CConnectionDriver;
use GeneralPurposeIO\NutsAndBolts\BusQueue;
use Microscrap\ScrapyardFTDI\BridgeMode;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\FtdiBridge;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseDevice;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Voyager\Contracts\IOPools\Loop as LoopInterface;
use Voyager\Contracts\IOPools\Promise;

/**
 * I2C on an FTDI interface's MPSSE engine. The driver opens the engine and shares it with the ftdi DigitalIO driver,
 * so D4-D7 and C0-C7 stay usable as pins. Offloaded jobs cannot leave the process (libusb claims the device), so they
 * run in a loop fiber against the real slave, and their USB traffic rides the engine's pump: one queue per board.
 */
class MpsseI2CConnectionDriver extends I2CConnectionDriver
{
    public function __construct(
        private readonly MpsseDigitalIOConnectionDriver $digital,
    ) {
        parent::__construct();
    }

    protected function newConnection(int|string $device): MpsseI2CConnectionFactory
    {
        if (is_int($device)) {
            throw new I2CException('MPSSE device must be a string');
        }

        if (is_null(MpsseDevice::tryFrom($device))) {
            throw new I2CException("Invalid MPSSE device {$device}");
        }

        if ($this->digital->connections->has($device)) {
            throw new I2CException("{$device} is already open for SPI or DigitalIO: its one MPSSE engine runs one protocol at a time.");
        }

        FtdiBridge::ensureFree($device, BridgeMode::MPSSE);

        return new MpsseI2CConnectionFactory($device, $this);
    }

    protected function getTransport(int|string $device, int $slave_address): MpsseI2CTransport
    {
        return new MpsseI2CTransport($slave_address, $this->connections->get($device));
    }

    /** @param  MpsseEngine  $handle */
    public function register(string $name, mixed $handle): static
    {
        $this->digital->register($name, $handle);

        return parent::register($name, $handle);
    }

    /** Pins on the shared engine close first; this driver opened the engine and closes it last. */
    public function disconnect(string|int $device): void
    {
        $this->digital->disconnect($device);

        parent::disconnect($device);
    }

    public function offload(string|int $device, int $address, BusJob $job, ?string $pool = null): Promise
    {
        if (! is_null($pool)) {
            throw I2CException::offloadPoolUnsupported($pool);
        }

        return parent::offload($device, $address, $job);
    }

    protected function queueKey(string|int $device, int $address): string
    {
        return (string) $device;
    }

    protected function dispatch(string|int $device, int $address, BusJob $job, ?string $pool, LoopInterface $loop, BusQueue $queue): Promise
    {
        $this->connections->get($device)->rideOn($loop);

        return $loop->async(function () use ($device, $address, $job, $queue): mixed {
            $queue->claim(Fiber::getCurrent());

            return $job->run($this->device($device, $address));
        });
    }

    /** @param  MpsseEngine  $handle */
    protected function closeConnection(mixed $handle): void
    {
        $handle->close();
    }
}
