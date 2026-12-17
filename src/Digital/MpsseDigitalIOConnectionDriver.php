<?php

namespace Microscrap\ScrapyardFTDI\Digital;

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Contracts\Digital\LineBias;
use GeneralPurposeIO\Digital\DigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\BridgeMode;
use Microscrap\ScrapyardFTDI\FtdiBridge;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseDevice;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseEngine;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseStream;

/** Pins 0-3 are D4-D7 and 4-11 are C0-C7, on an engine of this driver's own or on the one I2C or SPI opened. */
class MpsseDigitalIOConnectionDriver extends DigitalIOConnectionDriver
{
    protected function newConnection(int|string $device): MpsseDigitalIOConnectionFactory
    {
        if (is_int($device)) {
            throw new DigitalIOException('MPSSE device must be a string');
        }

        if (is_null(MpsseDevice::tryFrom($device))) {
            throw new DigitalIOException("Invalid MPSSE device {$device}");
        }

        FtdiBridge::ensureFree($device, BridgeMode::MPSSE);

        return new MpsseDigitalIOConnectionFactory($device, $this);
    }

    /** Every MPSSE protocol registers its engine here, so this is where the board is taken for MPSSE. */
    public function register(string $name, mixed $handle): static
    {
        FtdiBridge::claim($name, BridgeMode::MPSSE);

        return parent::register($name, $handle);
    }

    /** I2C and SPI disconnect through here too, so the board is given back once, whichever protocol opened it. */
    public function disconnect(string|int $device): void
    {
        parent::disconnect($device);

        FtdiBridge::release((string) $device, BridgeMode::MPSSE);
    }

    protected function getOutputTransport(string|int $device, int $pin): MpsseDigitalOutputTransport
    {
        $taken = $this->pins["{$device}:{$pin}"] ?? null;

        if (! is_null($taken)) {
            return $taken instanceof MpsseDigitalOutputTransport ? $taken : throw new DigitalIOException("Pin {$pin} on device {$device} is not an output");
        }

        return $this->pins["{$device}:{$pin}"] = new MpsseDigitalOutputTransport($pin, $this->directed($device, $pin, true));
    }

    protected function getInputTransport(string|int $device, int $pin, LineBias $bias = LineBias::AS_IS, bool $active_low = false): MpsseDigitalInputTransport
    {
        $taken = $this->pins["{$device}:{$pin}"] ?? null;

        if (! is_null($taken)) {
            return $taken instanceof MpsseDigitalInputTransport ? $taken : throw new DigitalIOException("Pin {$pin} on device {$device} is not an input");
        }

        return $this->pins["{$device}:{$pin}"] = new MpsseDigitalInputTransport($pin, $this->directed($device, $pin, false));
    }

    /**
     * Closes only an engine this driver opened. One another protocol's driver opened and shared here is closed by that
     * driver's disconnect().
     *
     * @param  MpsseEngine  $handle
     */
    protected function closeConnection(mixed $handle): void
    {
        if ($handle->mode === MpsseMode::PINS) {
            $handle->close();
        }
    }

    /** The device's engine, with $pin turned to an output or an input. */
    private function directed(string|int $device, int $pin, bool $output): MpsseEngine
    {
        if ($pin < 0 || $pin > 11) {
            throw new DigitalIOException("There is no pin {$pin} on {$device}: 0-3 are D4-D7, 4-11 are C0-C7.");
        }

        /** @var MpsseEngine $engine */
        $engine = $this->connections->get($device);

        $engine->turn(function () use ($engine, $pin, $output): void {
            $engine->direction($stream = new MpsseStream, $pin, $output);
            $engine->send($stream);
        });

        return $engine;
    }
}
