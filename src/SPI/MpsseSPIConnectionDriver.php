<?php

namespace Microscrap\ScrapyardFTDI\SPI;

use Fiber;
use GeneralPurposeIO\Contracts\NutsAndBolts\BusJob;
use GeneralPurposeIO\Contracts\SPI\SPIException;
use GeneralPurposeIO\NutsAndBolts\BusQueue;
use GeneralPurposeIO\SPI\SPIConnectionDriver;
use Microscrap\ScrapyardFTDI\BridgeMode;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\FtdiBridge;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseDevice;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;
use Voyager\Contracts\IOPools\Loop as LoopInterface;
use Voyager\Contracts\IOPools\Promise;

/**
 * SPI on an FTDI interface's MPSSE engine. The driver opens the engine and shares it with the ftdi DigitalIO driver,
 * so the spare lines stay usable as pins. A chip select is a pin: 0-3 are D4-D7, 4-11 are C0-C7. D3, the engine's own
 * chip select, stays high. Offloaded jobs cannot leave the process (libusb claims the device), so they run in a loop
 * fiber against the real slave, and their USB traffic rides the engine's pump.
 */
class MpsseSPIConnectionDriver extends SPIConnectionDriver
{
    public function __construct(
        private readonly MpsseDigitalIOConnectionDriver $digital,
    ) {
        parent::__construct();
    }

    protected function newConnection(int|string $device): MpsseSPIConnectionFactory
    {
        if (is_int($device)) {
            throw new SPIException('MPSSE device must be a string');
        }

        if (is_null(MpsseDevice::tryFrom($device))) {
            throw new SPIException("Invalid MPSSE device {$device}");
        }

        if ($this->digital->connections->has($device)) {
            throw SPIException::bridgeInUse($device);
        }

        FtdiBridge::ensureFree($device, BridgeMode::MPSSE);

        return new MpsseSPIConnectionFactory($device, $this);
    }

    /**
     * Every pin's level starts high, while it is still an input: a chip select claimed later turns to an output already
     * high, never selecting its chip while another slave talks.
     *
     * @param  MpsseEngine  $handle
     */
    public function register(string|int $name, mixed $handle): static
    {
        $handle->turn(function () use ($handle): void {
            $stream = new MpsseStream;

            foreach (range(0, 11) as $pin) {
                $handle->level($stream, $pin, true);
            }

            $handle->send($stream);
        });

        $this->digital->register($name, $handle);

        return parent::register($name, $handle);
    }

    /** Pins on the shared engine close first; this driver opened the engine and closes it last. */
    public function disconnect(string|int $device): void
    {
        $this->digital->disconnect($device);

        parent::disconnect($device);
    }

    public function offload(string|int $device, int $chip_select, BusJob $job, ?string $pool = null): Promise
    {
        if (! is_null($pool)) {
            throw SPIException::offloadPoolUnsupported($pool);
        }

        return parent::offload($device, $chip_select, $job);
    }

    protected function getTransport(int|string $device, int $chip_select): MpsseSPITransport
    {
        if ($chip_select < 0 || $chip_select > 11) {
            throw SPIException::invalidChipSelectPin($device, $chip_select);
        }

        $this->digital->output($device, $chip_select);          // an output from now on: DigitalIO can no longer take it as an input

        return new MpsseSPITransport($chip_select, $this->connections->get($device));
    }

    /** The job runs here, in a loop fiber, against the real slave; the pump carries its USB traffic. */
    protected function dispatch(string|int $device, int $chip_select, BusJob $job, ?string $pool, LoopInterface $loop, BusQueue $queue): Promise
    {
        $this->connections->get($device)->rideOn($loop);

        return $loop->async(function () use ($device, $chip_select, $job, $queue): mixed {
            $queue->claim(Fiber::getCurrent());

            return $job->run($this->device($device, $chip_select));
        });
    }

    /** @param  MpsseEngine  $handle */
    protected function closeConnection(mixed $handle): void
    {
        $handle->close();
    }
}
