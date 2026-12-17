<?php

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use Microscrap\ScrapyardFTDI\Digital\MpsseDigitalIOConnectionDriver;
use Microscrap\ScrapyardFTDI\Mpsse\MpsseMode;

beforeEach(fn () => forgetBridges());
afterEach(fn () => forgetBridges());

it('refuses an int, an unknown device and a pin the board has not', function () {
    $driver = new MpsseDigitalIOConnectionDriver;
    $driver->register('ft232h', scriptedEngine(MpsseMode::PINS)[0]);

    expect(fn () => $driver->connectTo(0))->toThrow(DigitalIOException::class, 'must be a string')
        ->and(fn () => $driver->connectTo('toaster'))->toThrow(DigitalIOException::class, 'Invalid MPSSE device')
        ->and(fn () => $driver->output('ft232h', 12))->toThrow(DigitalIOException::class, 'no pin 12');
});

it('turns a pin to an input, drives an output and says whether the line followed', function () {
    [$engine, $link] = scriptedEngine(MpsseMode::PINS);
    $driver = new MpsseDigitalIOConnectionDriver;
    $driver->register('ft232h', $engine);
    $in = $driver->input('ft232h', 5);          // C1
    $out = $driver->output('ft232h', 1);        // D5
    $link->sent = [];
    $link->replies = ["\x20\x00", "\x00\x00", "\x00\x02"];

    expect([$out->write(true), $out->write(true), $in->read()])->toBe([true, false, true])
        ->and(wire($link->sent[0]))->toBe(['D zz1z1z01']);
});

it('closes a pin without closing the board, and disconnect() closes both', function () {
    [$engine, $link] = scriptedEngine(MpsseMode::PINS);
    $driver = new MpsseDigitalIOConnectionDriver;
    $driver->register('ft232h', $engine);

    $in = $driver->input('ft232h', 5);
    $out = $driver->output('ft232h', 6);
    $in->close();

    expect($out->closed())->toBeFalse()
        ->and($link->closed)->toBeFalse();

    $driver->disconnect('ft232h');

    expect($link->closed)->toBeTrue()
        ->and($driver->connections->has('ft232h'))->toBeFalse()
        ->and(fn () => $out->read())->toThrow(DigitalIOException::class, 'closed')
        ->and(fn () => $out->write(true))->toThrow(DigitalIOException::class, 'closed');
});
